<?php

namespace LedgerKit;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LedgerKit\Exceptions\AlreadyReversedException;
use LedgerKit\Exceptions\IdempotencyConflictException;
use LedgerKit\Exceptions\InvalidAmountException;
use LedgerKit\Exceptions\InvalidEntryException;
use LedgerKit\Exceptions\UnbalancedEntryException;
use LedgerKit\Exceptions\UnknownAccountException;
use LedgerKit\Models\Account;

/**
 * Immutable builder for one balanced entry. Every mutator returns a new draft,
 * so a half-built draft can be shared or reused without surprises.
 */
final class EntryDraft
{
    private const MAX_DESCRIPTION = 255;

    private const MAX_EXTERNAL_REF = 191;

    private const MAX_ACTOR = 191;

    private const MAX_IDEMPOTENCY_KEY = 191;

    /**
     * ISO 4217 minor unit exponents that are not 2. Anything unlisted is 2,
     * which covers the overwhelming majority of circulating currencies.
     *
     * @var array<string, int>
     */
    private const MINOR_UNIT_EXPONENTS = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0,
        'KMF' => 0, 'KRW' => 0, 'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'VND' => 0,
        'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3,
        'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
    ];

    /**
     * @param  list<array{account: Account|string, amount: int|string|float, sign: int}>  $lines
     */
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly array $lines = [],
        private readonly ?string $description = null,
        private readonly ?string $externalRef = null,
        private readonly ?string $actor = null,
        private readonly ?DateTimeInterface $postedAt = null,
        private readonly ?string $reversesEntryId = null,
        private readonly ?string $idempotencyKey = null,
    ) {}

    /**
     * A debit stores a positive amount. Passing a negative amount therefore
     * flips the side, which is what makes a reversal a plain negation.
     *
     * @param  int|string  $amount  Minor units, or an exact decimal string such as '12.50'.
     *                              Floats are accepted by the signature only so they can be
     *                              rejected with invalid_amount instead of a TypeError.
     */
    public function debit(Account|string $account, int|string|float $amount): self
    {
        return $this->withLine($account, $amount, 1);
    }

    /**
     * A credit stores a negative amount; see debit() for the amount contract.
     *
     * @param  int|string  $amount
     */
    public function credit(Account|string $account, int|string|float $amount): self
    {
        return $this->withLine($account, $amount, -1);
    }

    public function describe(string $description): self
    {
        $this->assertMetadata($description, self::MAX_DESCRIPTION, 'description');

        return $this->with(description: $description);
    }

    public function externalRef(string $ref): self
    {
        $this->assertMetadata($ref, self::MAX_EXTERNAL_REF, 'external_ref');

        return $this->with(externalRef: $ref);
    }

    public function actor(string $actor): self
    {
        $this->assertMetadata($actor, self::MAX_ACTOR, 'actor');

        return $this->with(actor: $actor);
    }

    /**
     * Business effective time; drives as-of queries. Defaults to now.
     *
     * Any time zone is accepted: the instant is what counts, and compile()
     * stores it in the application time zone. The value is copied, so later
     * changes to a mutable DateTime passed here do not reach the draft.
     */
    public function postedAt(DateTimeInterface $at): self
    {
        $at = DateTimeImmutable::createFromInterface($at);

        return $this->with(postedAt: $at);
    }

    /**
     * A retry with the same key and the same lines returns the entry the first
     * call posted instead of posting twice; the same key with different lines
     * is refused with idempotency_conflict. Metadata and posted_at are not
     * compared, so a retry may carry a fresh timestamp.
     *
     * @throws InvalidEntryException
     */
    public function withIdempotencyKey(string $key): self
    {
        $this->assertMetadata($key, self::MAX_IDEMPOTENCY_KEY, 'idempotency_key');

        return $this->with(idempotencyKey: $key);
    }

    /**
     * Validates the draft and writes the entry and its postings in one
     * transaction.
     *
     * @throws UnbalancedEntryException|InvalidAmountException|UnknownAccountException
     * @throws IdempotencyConflictException|AlreadyReversedException
     */
    public function post(): PostedEntry
    {
        return $this->ledger->post($this);
    }

    /** @internal */
    public function idempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    /** @internal */
    public function reversesEntryId(): ?string
    {
        return $this->reversesEntryId;
    }

    /**
     * Marks the draft as the reversal of an entry. The unique index on
     * reverses_entry_id is what makes at most one reversal per entry true.
     *
     * @internal Use Ledger::reverse().
     */
    public function reversing(string $entryId): self
    {
        return $this->with(reversesEntryId: $entryId);
    }

    /**
     * Runs every PHP side check and returns the exact rows to insert. No write
     * SQL has run when this returns, so a rejected draft persists nothing.
     *
     * @internal
     *
     * @return array{entry: array<string, mixed>, postings: list<array<string, mixed>>}
     *
     * @throws UnbalancedEntryException|InvalidAmountException|UnknownAccountException
     */
    public function compile(): array
    {
        if (count($this->lines) < 2) {
            throw UnbalancedEntryException::tooFewLines(count($this->lines));
        }

        $accounts = $this->resolveAccounts();

        $now = Carbon::now();

        // The query builder writes a DateTime as its wall clock time and drops
        // the offset, and posted_at is a zoneless column read back (and compared
        // by balanceAsOf) in the application time zone. Converting here keeps a
        // value given in any other zone at the instant it names.
        $postedAt = $this->postedAt !== null
            ? Carbon::instance($this->postedAt)->setTimezone(config('app.timezone', 'UTC'))
            : $now;
        $entryId = (string) Str::ulid();

        $postings = [];
        $sums = [];

        foreach ($this->lines as $index => $line) {
            $account = $accounts[$index];
            $amount = $line['sign'] * $this->toMinorUnits($line['amount'], $account->currency);

            $postings[] = [
                'entry_id' => $entryId,
                'account_id' => $account->id,
                'currency' => $account->currency,
                'amount' => $amount,
                'posted_at' => $postedAt,
                'created_at' => $now,
            ];

            // bcmath, not +=: a sum of two int64 amounts can leave PHP's int range.
            $sums[$account->currency] = bcadd($sums[$account->currency] ?? '0', (string) $amount);
        }

        foreach ($sums as $currency => $sum) {
            if (bccomp($sum, '0') !== 0) {
                throw UnbalancedEntryException::currency($currency, $sum);
            }
        }

        return [
            'entry' => [
                'id' => $entryId,
                'idempotency_key' => $this->idempotencyKey,
                'idempotency_fingerprint' => $this->idempotencyKey === null ? null : self::fingerprint($postings),
                'description' => $this->description,
                'external_ref' => $this->externalRef,
                'actor' => $this->actor,
                'reverses_entry_id' => $this->reversesEntryId,
                'posted_at' => $postedAt,
                'created_at' => $now,
            ],
            'postings' => $postings,
        ];
    }

    /**
     * The economic content of an entry: its (account, currency, amount) lines
     * in a canonical order, hashed. Line order and metadata do not change it.
     *
     * @internal
     *
     * @param  iterable<array{account_id: int|string, currency: string, amount: int|string}>  $postings
     */
    public static function fingerprint(iterable $postings): string
    {
        $lines = [];

        foreach ($postings as $posting) {
            $lines[] = sprintf('%d:%s:%d', $posting['account_id'], $posting['currency'], $posting['amount']);
        }

        sort($lines, SORT_STRING);

        return hash('sha256', implode("\n", $lines));
    }

    /**
     * Copies the draft with the named fields replaced.
     *
     * @param  list<array{account: Account|string, amount: int|string|float, sign: int}>|null  $lines
     */
    private function with(
        ?array $lines = null,
        ?string $description = null,
        ?string $externalRef = null,
        ?string $actor = null,
        ?DateTimeInterface $postedAt = null,
        ?string $reversesEntryId = null,
        ?string $idempotencyKey = null,
    ): self {
        return new self(
            $this->ledger,
            $lines ?? $this->lines,
            $description ?? $this->description,
            $externalRef ?? $this->externalRef,
            $actor ?? $this->actor,
            $postedAt ?? $this->postedAt,
            $reversesEntryId ?? $this->reversesEntryId,
            $idempotencyKey ?? $this->idempotencyKey,
        );
    }

    private function withLine(Account|string $account, int|string|float $amount, int $sign): self
    {
        $lines = [...$this->lines, ['account' => $account, 'amount' => $amount, 'sign' => $sign]];

        return $this->with(lines: $lines);
    }

    /**
     * Every referenced code in one query; a model handed back to us is trusted
     * only once it is known to exist.
     *
     * @return array<int, Account>
     *
     * @throws UnknownAccountException
     */
    private function resolveAccounts(): array
    {
        $codes = [];

        foreach ($this->lines as $line) {
            if (is_string($line['account'])) {
                $codes[$line['account']] = true;
            }
        }

        $found = $codes === []
            ? []
            : Account::query()->whereIn('code', array_keys($codes))->get()->keyBy('code')->all();

        $resolved = [];

        foreach ($this->lines as $index => $line) {
            $account = $line['account'];

            if ($account instanceof Account) {
                if (! $account->exists) {
                    throw UnknownAccountException::forCode((string) $account->code);
                }

                $resolved[$index] = $account;

                continue;
            }

            if (! isset($found[$account])) {
                throw UnknownAccountException::forCode($account);
            }

            $resolved[$index] = $found[$account];
        }

        return $resolved;
    }

    /**
     * Minor units are the only stored form. Decimal strings convert here once
     * with bcmath against the currency exponent; sub-minor precision is a
     * caller bug and is refused rather than rounded away.
     *
     * @throws InvalidAmountException
     */
    private function toMinorUnits(int|string|float $amount, string $currency): int
    {
        if (is_float($amount)) {
            throw InvalidAmountException::floatInput($currency);
        }

        $value = is_int($amount)
            ? $this->assertIntegerRange((string) $amount, $currency)
            : $this->convertDecimalString($amount, $currency);

        if ($value === 0) {
            throw InvalidAmountException::zero($currency);
        }

        return $value;
    }

    /**
     * @throws InvalidAmountException
     */
    private function convertDecimalString(string $amount, string $currency): int
    {
        // D: without it `$` also matches before a trailing newline, and bcmath
        // would then raise a ValueError instead of invalid_amount.
        if (preg_match('/^-?\d+(\.\d+)?$/D', $amount) !== 1) {
            throw InvalidAmountException::format($currency);
        }

        $exponent = self::MINOR_UNIT_EXPONENTS[$currency] ?? 2;
        $factor = bcpow('10', (string) $exponent);

        $fraction = strrchr($amount, '.');
        $places = $fraction === false ? 0 : strlen($fraction) - 1;
        $scale = max($places - $exponent, 0);

        $exact = bcmul($amount, $factor, $scale);
        $truncated = bcmul($amount, $factor, 0);

        if (bccomp($exact, $truncated, $scale) !== 0) {
            throw InvalidAmountException::precision($currency, $exponent);
        }

        return $this->assertIntegerRange($truncated, $currency);
    }

    /**
     * Bounds the magnitude by PHP_INT_MAX rather than PHP_INT_MIN so negating
     * for the credit side, or for a reversal, can never overflow.
     *
     * @throws InvalidAmountException
     */
    private function assertIntegerRange(string $value, string $currency): int
    {
        if (bccomp($value, (string) PHP_INT_MAX, 0) > 0 || bccomp($value, '-'.PHP_INT_MAX, 0) < 0) {
            throw InvalidAmountException::outOfRange($currency);
        }

        return (int) $value;
    }

    /**
     * @throws InvalidEntryException
     */
    private function assertMetadata(string $value, int $max, string $field): void
    {
        if ($value === '' || mb_strlen($value) > $max) {
            throw InvalidEntryException::metadataLength($field, $max);
        }
    }
}
