<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LedgerKit\AccountType;
use LedgerKit\Exceptions\UnknownAccountException;
use LedgerKit\Facades\Ledger;
use LedgerKit\Models\Account;

/**
 * Entries are written as raw rows until the posting path lands; each one is a
 * complete balanced entry in one transaction, exactly as post() will write it.
 *
 * @param  list<array{0: Account, 1: int}>  $lines
 */
function balanceEntry(array $lines, string $postedAt = '2026-01-15 10:00:00', ?string $createdAt = null): string
{
    return DB::transaction(function () use ($lines, $postedAt, $createdAt) {
        $id = (string) Str::ulid();
        $createdAt ??= now()->format('Y-m-d H:i:s');

        DB::table('ledger_entries')->insert(['id' => $id, 'posted_at' => $postedAt, 'created_at' => $createdAt]);

        foreach ($lines as [$account, $amount]) {
            DB::table('ledger_postings')->insert([
                'entry_id' => $id,
                'account_id' => $account->id,
                'currency' => $account->currency,
                'amount' => $amount,
                'posted_at' => $postedAt,
                'created_at' => $createdAt,
            ]);
        }

        return $id;
    });
}

function balanceSnapshot(Account $account, int $boundary, int $balance, int $count): void
{
    DB::table('ledger_balance_snapshots')->insert([
        'account_id' => $account->id,
        'last_posting_id' => $boundary,
        'balance' => $balance,
        'posting_count' => $count,
        'created_at' => now(),
    ]);
}

function lastPostingId(): int
{
    return (int) DB::table('ledger_postings')->max('id');
}

beforeEach(function () {
    $this->cash = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');
    $this->revenue = Ledger::createAccount('revenue.main', 'Revenue', AccountType::Income, 'USD');
});

it('reads zero for an account with no postings', function () {
    expect(Ledger::balance($this->cash))->toBe(0)
        ->and(Ledger::balanceAsOf($this->cash, now()))->toBe(0);
});

it('returns the signed debit positive sum of the postings', function () {
    balanceEntry([[$this->cash, 10_000], [$this->revenue, -10_000]]);
    balanceEntry([[$this->cash, -2_500], [$this->revenue, 2_500]]);

    expect(Ledger::balance($this->cash))->toBe(7_500)
        ->and(Ledger::balance($this->revenue))->toBe(-7_500);
});

it('accepts an account code or a model', function () {
    balanceEntry([[$this->cash, 400], [$this->revenue, -400]]);

    expect(Ledger::balance('cash.main'))->toBe(400)
        ->and(Ledger::balanceAsOf('cash.main', now()))->toBe(400)
        ->and(Ledger::balance(Account::query()->where('code', 'cash.main')->firstOrFail()))->toBe(400);
});

it('throws unknown_account for a code or an unsaved model', function (Closure $call) {
    expect($call)->toThrow(UnknownAccountException::class);
})->with([
    'unknown code' => fn () => Ledger::balance('missing.account'),
    'unknown code, as of' => fn () => Ledger::balanceAsOf('missing.account', now()),
    'unsaved model' => fn () => Ledger::balance(new Account(['code' => 'cash.new'])),
]);

it('starts from the latest snapshot and adds only the postings past it', function () {
    balanceEntry([[$this->cash, 10_000], [$this->revenue, -10_000]]);
    $first = lastPostingId();
    balanceEntry([[$this->cash, 2_000], [$this->revenue, -2_000]]);
    $second = lastPostingId();
    balanceEntry([[$this->cash, 300], [$this->revenue, -300]]);

    // Deliberately not the true sums, so the result shows which rows were read.
    balanceSnapshot($this->cash, $first, 1, 1);
    balanceSnapshot($this->cash, $second, 50, 2);

    expect(Ledger::balance($this->cash))->toBe(50 + 300);
});

it('equals a full recomputation when the snapshot is consistent', function () {
    balanceEntry([[$this->cash, 10_000], [$this->revenue, -10_000]]);
    balanceEntry([[$this->cash, 2_000], [$this->revenue, -2_000]]);
    balanceSnapshot($this->cash, lastPostingId(), 12_000, 2);
    balanceEntry([[$this->cash, -700], [$this->revenue, 700]]);

    expect(Ledger::balance($this->cash))->toBe(11_300)
        ->and(Ledger::balanceAsOf($this->cash, now()->addYear()))->toBe(11_300);
});

it('reads as of a business date, counting backdated entries in their period', function () {
    balanceEntry([[$this->cash, 1_000], [$this->revenue, -1_000]], '2026-01-10 09:00:00');
    balanceEntry([[$this->cash, 200], [$this->revenue, -200]], '2026-02-01 00:00:00');
    // Written last, dated first.
    balanceEntry([[$this->cash, 30], [$this->revenue, -30]], '2025-12-31 23:59:59');

    expect(Ledger::balanceAsOf($this->cash, Carbon::parse('2025-12-31 23:59:58')))->toBe(0)
        ->and(Ledger::balanceAsOf($this->cash, Carbon::parse('2025-12-31 23:59:59')))->toBe(30)
        ->and(Ledger::balanceAsOf($this->cash, Carbon::parse('2026-01-31 23:59:59')))->toBe(1_030)
        ->and(Ledger::balanceAsOf($this->cash, Carbon::parse('2026-02-01 00:00:00')))->toBe(1_230);
});

it('never reads snapshots for an as of balance', function () {
    balanceEntry([[$this->cash, 1_000], [$this->revenue, -1_000]], '2026-01-10 09:00:00');
    balanceSnapshot($this->cash, lastPostingId(), 999_999, 1);

    expect(Ledger::balanceAsOf($this->cash, Carbon::parse('2026-06-01')))->toBe(1_000);
});

it('compares an as of time in another time zone as the same instant', function () {
    balanceEntry([[$this->cash, 1_000], [$this->revenue, -1_000]], '2026-01-15 10:00:00');

    $karachi = new DateTimeZone('+05:00');

    expect(Ledger::balanceAsOf($this->cash, new DateTimeImmutable('2026-01-15 14:59:59', $karachi)))->toBe(0)
        ->and(Ledger::balanceAsOf($this->cash, new DateTimeImmutable('2026-01-15 15:00:00', $karachi)))->toBe(1_000);
});

it('refuses to return a balance beyond the integer range instead of losing precision', function () {
    balanceEntry([[$this->cash, PHP_INT_MAX], [$this->revenue, -PHP_INT_MAX]]);
    balanceEntry([[$this->cash, PHP_INT_MAX], [$this->revenue, -PHP_INT_MAX]]);

    expect(fn () => Ledger::balance($this->cash))->toThrow(OverflowException::class, 'balance of cash.main')
        ->and(fn () => Ledger::balanceAsOf($this->cash, now()))->toThrow(OverflowException::class);
});

it('refuses a snapshot plus tail that overflows', function () {
    balanceEntry([[$this->cash, 10], [$this->revenue, -10]]);
    balanceSnapshot($this->cash, lastPostingId(), 10, 1);
    balanceEntry([[$this->cash, PHP_INT_MAX], [$this->revenue, -PHP_INT_MAX]]);

    expect(fn () => Ledger::balance($this->cash))->toThrow(OverflowException::class);
});
