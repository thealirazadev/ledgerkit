<?php

namespace LedgerKit;

use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LedgerKit\Exceptions\IdempotencyConflictException;
use LedgerKit\Exceptions\InvalidAccountException;
use LedgerKit\Exceptions\InvalidAmountException;
use LedgerKit\Exceptions\UnbalancedEntryException;
use LedgerKit\Exceptions\UnknownAccountException;
use LedgerKit\Models\Account;
use LedgerKit\Models\BalanceSnapshot;
use LedgerKit\Models\Entry;
use LedgerKit\Support\ExactInteger;
use OverflowException;

class LedgerService
{
    // D: without it `$` also matches before a trailing newline, so "cash\n"
    // passed and was stored as a second, invisible-looking account code.
    private const CODE_PATTERN = '/^[a-z0-9._-]{1,64}$/D';

    private const CURRENCY_PATTERN = '/^[A-Z]{3}$/D';

    /**
     * @throws InvalidAccountException
     */
    public function createAccount(string $code, string $name, AccountType $type, string $currency): Account
    {
        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw InvalidAccountException::code($code);
        }

        if ($name === '' || mb_strlen($name) > 255) {
            throw InvalidAccountException::name($code);
        }

        if (preg_match(self::CURRENCY_PATTERN, $currency) !== 1) {
            throw InvalidAccountException::currency($code, $currency);
        }

        try {
            return Account::query()->create([
                'code' => $code,
                'name' => $name,
                'type' => $type,
                'currency' => $currency,
            ]);
        } catch (QueryException $e) {
            // Let the unique index decide the duplicate, not a read before it.
            if ($this->isUniqueViolation($e)) {
                throw InvalidAccountException::duplicateCode($code, $e);
            }

            throw $e;
        }
    }

    /** Starts an empty entry draft; every mutator returns a new draft. */
    public function entry(): EntryDraft
    {
        return new EntryDraft($this);
    }

    /**
     * Writes a validated draft: the entry row and all its postings in one
     * transaction, nothing else. A draft that fails validation writes nothing.
     *
     * With an idempotency key, the unique index on the key decides which of
     * two concurrent posts wins, not a read before the insert. The loser
     * rolls back, reads the winner, and gets it back as replayed when the
     * lines match, or idempotency_conflict when they do not. Inside a caller's
     * transaction the write runs in a savepoint, so a replay leaves the
     * caller's transaction usable.
     *
     * @internal Use EntryDraft::post().
     *
     * @throws UnbalancedEntryException|InvalidAmountException|UnknownAccountException
     * @throws IdempotencyConflictException
     */
    public function post(EntryDraft $draft): PostedEntry
    {
        $rows = $draft->compile();
        $connection = $this->connection();

        try {
            $connection->transaction(function () use ($connection, $rows): void {
                $connection->table('ledger_entries')->insert($rows['entry']);
                $connection->table('ledger_postings')->insert($rows['postings']);
            });
        } catch (QueryException $e) {
            $key = $rows['entry']['idempotency_key'];

            if ($key !== null && $this->isUniqueViolation($e)) {
                $existing = Entry::query()->where('idempotency_key', $key)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $rows['entry']['idempotency_fingerprint']);
                }
            }

            throw $e;
        }

        $entry = Entry::query()->findOrFail($rows['entry']['id']);
        $postings = $entry->postings()->get();

        Log::info('ledger.entry_posted', [
            'entry_id' => $entry->id,
            'line_count' => $postings->count(),
            'currencies' => implode(',', $postings->pluck('currency')->unique()->sort()->values()->all()),
        ]);

        return new PostedEntry($entry, $postings, false);
    }

    /**
     * @throws UnknownAccountException
     */
    public function account(string $code): Account
    {
        // A string that is not a valid code cannot name an account. Checking it
        // here, not in SQL, keeps the answer the same on every engine: MySQL's
        // default collation ignores case and trailing spaces, so 'CASH.MAIN '
        // would otherwise resolve there and miss on PostgreSQL.
        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw UnknownAccountException::forCode($code);
        }

        $account = Account::query()->where('code', $code)->first();

        if ($account === null) {
            throw UnknownAccountException::forCode($code);
        }

        return $account;
    }

    /**
     * Current balance in minor units, signed debit positive: asset and expense
     * accounts normally read positive, liability, income and equity negative.
     *
     * Reads the account's latest snapshot, when there is one, plus the postings
     * past its boundary; the result is identical to a full recomputation.
     * Never locks and never writes.
     *
     * @throws UnknownAccountException|OverflowException
     */
    public function balance(Account|string $account): int
    {
        $account = $this->resolveAccount($account);

        $snapshot = BalanceSnapshot::query()
            ->where('account_id', $account->id)
            ->orderByDesc('last_posting_id')
            ->first(['last_posting_id', 'balance']);

        $tail = $this->connection()->table('ledger_postings')
            ->where('account_id', $account->id)
            ->when($snapshot !== null, fn ($query) => $query->where('id', '>', $snapshot->last_posting_id))
            ->selectRaw('COALESCE(SUM(amount), 0) AS total')
            ->value('total');

        $tail = ExactInteger::fromSum($tail, "balance of {$account->code}");

        return $snapshot === null
            ? $tail
            : ExactInteger::add($snapshot->balance, $tail, "balance of {$account->code}");
    }

    /**
     * Balance in minor units over postings whose business posted_at is at or
     * before $at, so a backdated entry counts in the period it claims. Always
     * recomputes: snapshot boundaries are ordered by posting id, not by time.
     *
     * $at may carry any time zone; it is compared as the same instant in the
     * application time zone, which is the zone posted_at is stored in.
     *
     * @throws UnknownAccountException|OverflowException
     */
    public function balanceAsOf(Account|string $account, DateTimeInterface $at): int
    {
        $account = $this->resolveAccount($account);

        $total = $this->connection()->table('ledger_postings')
            ->where('account_id', $account->id)
            ->where('posted_at', '<=', Carbon::instance($at)->setTimezone(config('app.timezone', 'UTC')))
            ->selectRaw('COALESCE(SUM(amount), 0) AS total')
            ->value('total');

        return ExactInteger::fromSum($total, "balance of {$account->code}");
    }

    /**
     * A model is trusted only once it is known to be a stored account; a code
     * is looked up.
     *
     * @internal
     *
     * @throws UnknownAccountException
     */
    public function resolveAccount(Account|string $account): Account
    {
        if (is_string($account)) {
            return $this->account($account);
        }

        if (! $account->exists) {
            throw UnknownAccountException::forCode((string) $account->code);
        }

        return $account;
    }

    /** @internal */
    public function connection(): ConnectionInterface
    {
        return DB::connection(config('ledgerkit.connection'));
    }

    /**
     * @throws IdempotencyConflictException
     */
    private function replay(Entry $existing, string $attemptedFingerprint): PostedEntry
    {
        $key = (string) $existing->idempotency_key;
        $storedFingerprint = (string) $existing->idempotency_fingerprint;

        if (! hash_equals($storedFingerprint, $attemptedFingerprint)) {
            Log::warning('ledger.idempotency_conflict', [
                'idempotency_key' => $key,
                'stored_fingerprint' => $storedFingerprint,
                'attempted_fingerprint' => $attemptedFingerprint,
            ]);

            throw IdempotencyConflictException::forKey($key, $storedFingerprint, $attemptedFingerprint);
        }

        Log::info('ledger.entry_replayed', [
            'entry_id' => $existing->id,
            'idempotency_key' => $key,
        ]);

        return new PostedEntry($existing, $existing->postings()->get(), true);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $driverCode = $e->errorInfo[1] ?? null;

        return $e->getCode() === '23505' || $driverCode === 1062;
    }
}
