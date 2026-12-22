<?php

namespace LedgerKit;

use Closure;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LedgerKit\Exceptions\AlreadyReversedException;
use LedgerKit\Exceptions\CurrencyMismatchException;
use LedgerKit\Exceptions\IdempotencyConflictException;
use LedgerKit\Exceptions\InvalidAccountException;
use LedgerKit\Exceptions\InvalidAmountException;
use LedgerKit\Exceptions\InvalidEntryException;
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
     * @throws IdempotencyConflictException|AlreadyReversedException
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
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }

            // Two unique indexes can refuse an entry; re-read to tell which.
            $key = $rows['entry']['idempotency_key'];
            $existing = $key === null ? null : $this->committed(Entry::query())->where('idempotency_key', $key)->first();

            if ($existing !== null) {
                return $this->replay($existing, $rows['entry']['idempotency_fingerprint']);
            }

            $reversed = $rows['entry']['reverses_entry_id'];

            if ($reversed !== null && $this->committed(Entry::query())->where('reverses_entry_id', $reversed)->exists()) {
                throw AlreadyReversedException::forEntry($reversed, $e);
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
     * Moves $amount from one account to another as a two-line entry: a credit
     * to $from and a debit to $to. Both accounts must hold the same currency.
     * Idempotency works exactly as for post().
     *
     * @param  int|string  $amount  Positive minor units or an exact decimal string.
     *
     * @throws CurrencyMismatchException|InvalidAmountException|UnknownAccountException
     * @throws IdempotencyConflictException|InvalidEntryException
     */
    public function transfer(
        Account|string $from,
        Account|string $to,
        int|string $amount,
        ?string $description = null,
        ?string $externalRef = null,
        ?string $actor = null,
        ?string $idempotencyKey = null,
    ): PostedEntry {
        return $this->transferDraft($from, $to, $amount, $description, $externalRef, $actor, $idempotencyKey)->post();
    }

    /**
     * transfer() under a row lock on the $from account: $guard receives the
     * account's balance as it stands under the lock and throws to refuse the
     * transfer, which rolls everything back and propagates unchanged.
     *
     * The lock is cooperative. It serializes every caller of this method (and
     * the snapshot builder) on the same account, not lock-free post() or
     * transfer() calls, so every debit that must respect a floor has to come
     * through here.
     *
     * A retry whose idempotency key is already stored is replayed without
     * calling the guard: the money moved on the first call, and the balance
     * now reflects it.
     *
     * @param  int|string  $amount  Positive minor units or an exact decimal string.
     * @param  Closure(int): void  $guard
     *
     * @throws CurrencyMismatchException|InvalidAmountException|UnknownAccountException
     * @throws IdempotencyConflictException|InvalidEntryException
     */
    public function transferGuarded(
        Account|string $from,
        Account|string $to,
        int|string $amount,
        Closure $guard,
        ?string $description = null,
        ?string $externalRef = null,
        ?string $actor = null,
        ?string $idempotencyKey = null,
    ): PostedEntry {
        $from = $this->resolveAccount($from);
        $draft = $this->transferDraft($from, $to, $amount, $description, $externalRef, $actor, $idempotencyKey);
        $connection = $this->connection();

        // Inside a caller's transaction a plain MySQL read sees the snapshot
        // fixed by the caller's first read, so the guard would be handed a
        // balance from before the lock and could approve an overdraft. A
        // locking read sees what is committed. Outside one, the first plain
        // read comes after the lock and is already current, and staying lock
        // free there keeps opposite guarded transfers from deadlocking.
        $mysqlLockingRead = $connection->getDriverName() === 'mysql' && $connection->transactionLevel() > 0;

        return $connection->transaction(function () use ($connection, $from, $draft, $guard, $idempotencyKey, $mysqlLockingRead): PostedEntry {
            // FOR NO KEY UPDATE on PostgreSQL, not FOR UPDATE: every posting
            // insert takes a KEY SHARE lock on its account through the foreign
            // key, and FOR UPDATE blocks it, so a guarded transfer from A to B
            // and one from B to A deadlocked. FOR NO KEY UPDATE still conflicts
            // with itself and with the snapshot builder's FOR UPDATE, so both
            // stay serialized on this account. MySQL has no such mode.
            $lock = $connection->table('ledger_accounts')->where('id', $from->id);

            if ($connection->getDriverName() === 'pgsql') {
                $lock->lock('for no key update');
            } else {
                $lock->lockForUpdate();
            }

            $lock->value('id');

            $replay = $idempotencyKey !== null
                && $this->committed(Entry::query())->where('idempotency_key', $idempotencyKey)->exists();

            if (! $replay) {
                $guard($this->balanceOf($from, $mysqlLockingRead));
            }

            return $draft->post();
        });
    }

    /**
     * Posts a new entry that negates every posting of $entry and records which
     * entry it reverses. The original is never touched. The unique index on
     * reverses_entry_id allows one reversal per entry, also under a race; a
     * reversal can itself be reversed, which restores the original effect.
     *
     * @throws AlreadyReversedException|InvalidEntryException
     */
    public function reverse(Entry|string $entry, ?string $description = null, ?string $actor = null): PostedEntry
    {
        $original = $this->resolveEntry($entry);

        if (Entry::query()->where('reverses_entry_id', $original->id)->exists()) {
            throw AlreadyReversedException::forEntry($original->id);
        }

        $postings = $original->postings()->get();
        $accounts = Account::query()->whereIn('id', $postings->pluck('account_id')->unique()->all())->get()->keyBy('id');

        $draft = $this->entry()
            ->describe($description ?? "reversal of {$original->id}")
            ->reversing($original->id);

        if ($actor !== null) {
            $draft = $draft->actor($actor);
        }

        foreach ($postings as $posting) {
            // A debit of the negated amount stores exactly -amount.
            $draft = $draft->debit($accounts[$posting->account_id], -$posting->amount);
        }

        $result = $draft->post();

        Log::info('ledger.entry_reversed', [
            'entry_id' => $original->id,
            'reversal_entry_id' => $result->entry->id,
        ]);

        return $result;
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
        return $this->balanceOf($account, false);
    }

    /**
     * @throws UnknownAccountException|OverflowException
     */
    private function balanceOf(Account|string $account, bool $lockingRead): int
    {
        $account = $this->resolveAccount($account);

        $snapshot = BalanceSnapshot::query()
            ->where('account_id', $account->id)
            ->orderByDesc('last_posting_id')
            ->first(['last_posting_id', 'balance']);

        $tail = $this->connection()->table('ledger_postings')
            ->where('account_id', $account->id)
            ->when($snapshot !== null, fn ($query) => $query->where('id', '>', $snapshot->last_posting_id))
            // An older snapshot only lengthens the tail, so locking the tail
            // alone is enough for a current answer.
            ->when($lockingRead, fn ($query) => $query->sharedLock())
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
     * @throws CurrencyMismatchException|InvalidAmountException|UnknownAccountException|InvalidEntryException
     */
    private function transferDraft(
        Account|string $from,
        Account|string $to,
        int|string $amount,
        ?string $description,
        ?string $externalRef,
        ?string $actor,
        ?string $idempotencyKey,
    ): EntryDraft {
        $from = $this->resolveAccount($from);
        $to = $this->resolveAccount($to);

        if ($from->currency !== $to->currency) {
            throw CurrencyMismatchException::transfer($from->code, $from->currency, $to->code, $to->currency);
        }

        // A negative amount would silently move money the other way.
        if ((is_int($amount) && $amount < 0) || (is_string($amount) && str_starts_with($amount, '-'))) {
            throw InvalidAmountException::negativeTransfer($from->currency);
        }

        $draft = $this->entry()->credit($from, $amount)->debit($to, $amount);

        foreach (['describe' => $description, 'externalRef' => $externalRef, 'actor' => $actor, 'withIdempotencyKey' => $idempotencyKey] as $method => $value) {
            if ($value !== null) {
                $draft = $draft->{$method}($value);
            }
        }

        return $draft;
    }

    /**
     * @throws InvalidEntryException
     */
    private function resolveEntry(Entry|string $entry): Entry
    {
        if ($entry instanceof Entry) {
            if (! $entry->exists) {
                throw InvalidEntryException::unknownEntry((string) $entry->id);
            }

            return $entry;
        }

        return Entry::query()->find($entry) ?? throw InvalidEntryException::unknownEntry($entry);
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

        return new PostedEntry($existing, $this->committed($existing->postings()->getQuery())->get(), true);
    }

    /**
     * Inside a caller's transaction a plain MySQL read sees the snapshot of its
     * first read and misses a winner committed since; a locking read does not.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function committed(Builder $query): Builder
    {
        return $this->connection()->getDriverName() === 'mysql' ? $query->sharedLock() : $query;
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $driverCode = $e->errorInfo[1] ?? null;

        return $e->getCode() === '23505' || $driverCode === 1062;
    }
}
