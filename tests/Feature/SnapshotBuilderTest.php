<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LedgerKit\AccountType;
use LedgerKit\Exceptions\UnknownAccountException;
use LedgerKit\Facades\Ledger;
use LedgerKit\Models\Account;
use LedgerKit\Models\BalanceSnapshot;
use LedgerKit\SnapshotBuilder;

/**
 * Raw, balanced entries written in one transaction until the posting path
 * lands. $ageSeconds back-dates created_at, the column the safety window reads.
 *
 * @param  list<array{0: Account, 1: int}>  $lines
 */
function settledEntry(array $lines, int $ageSeconds = 3_600): void
{
    DB::transaction(function () use ($lines, $ageSeconds) {
        $id = (string) Str::ulid();
        $createdAt = now()->subSeconds($ageSeconds)->format('Y-m-d H:i:s');

        DB::table('ledger_entries')->insert(['id' => $id, 'posted_at' => $createdAt, 'created_at' => $createdAt]);

        foreach ($lines as [$account, $amount]) {
            DB::table('ledger_postings')->insert([
                'entry_id' => $id,
                'account_id' => $account->id,
                'currency' => $account->currency,
                'amount' => $amount,
                'posted_at' => $createdAt,
                'created_at' => $createdAt,
            ]);
        }
    });
}

function fullRecomputation(Account $account, int $boundary): array
{
    $row = DB::table('ledger_postings')
        ->where('account_id', $account->id)
        ->where('id', '<=', $boundary)
        ->selectRaw('COALESCE(SUM(amount), 0) AS balance, COUNT(*) AS posting_count')
        ->first();

    return [(int) $row->balance, (int) $row->posting_count];
}

function postingIdsOf(Account $account): array
{
    return DB::table('ledger_postings')->where('account_id', $account->id)->orderBy('id')->pluck('id')
        ->map(fn ($id) => (int) $id)->all();
}

beforeEach(function () {
    config(['ledgerkit.snapshot.min_tail' => 1, 'ledgerkit.snapshot.safety_window_seconds' => 300]);

    $this->cash = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');
    $this->revenue = Ledger::createAccount('revenue.main', 'Revenue', AccountType::Income, 'USD');
    $this->builder = app(SnapshotBuilder::class);
});

it('builds a first snapshot equal to a full recomputation', function () {
    settledEntry([[$this->cash, 10_000], [$this->revenue, -10_000]]);
    settledEntry([[$this->cash, -2_500], [$this->revenue, 2_500]]);

    $snapshot = $this->builder->build('cash.main');

    expect($snapshot)->toBeInstanceOf(BalanceSnapshot::class)
        ->and($snapshot->account_id)->toBe($this->cash->id)
        ->and($snapshot->last_posting_id)->toBe(max(postingIdsOf($this->cash)))
        ->and([$snapshot->balance, $snapshot->posting_count])->toBe([7_500, 2])
        ->and([$snapshot->balance, $snapshot->posting_count])
        ->toBe(fullRecomputation($this->cash, $snapshot->last_posting_id));
});

it('keeps postings younger than the safety window out of the boundary', function () {
    settledEntry([[$this->cash, 1_000], [$this->revenue, -1_000]], ageSeconds: 3_600);
    $settled = max(postingIdsOf($this->cash));
    settledEntry([[$this->cash, 50], [$this->revenue, -50]], ageSeconds: 10);

    $snapshot = $this->builder->build($this->cash);

    expect($snapshot->last_posting_id)->toBe($settled)
        ->and($snapshot->balance)->toBe(1_000)
        ->and(Ledger::balance($this->cash))->toBe(1_050);
});

it('writes nothing when nothing settled past the last boundary', function () {
    expect($this->builder->build($this->cash))->toBeNull();

    settledEntry([[$this->cash, 1_000], [$this->revenue, -1_000]]);
    $this->builder->build($this->cash);

    settledEntry([[$this->cash, 5], [$this->revenue, -5]], ageSeconds: 10);

    expect($this->builder->build($this->cash))->toBeNull()
        ->and($this->builder->attempt($this->cash)->skipReason)->toBe(
            'no postings older than 300s past boundary '.postingIdsOf($this->cash)[0]
        )
        ->and(BalanceSnapshot::query()->count())->toBe(1);
});

it('builds incrementally from the previous snapshot', function () {
    settledEntry([[$this->cash, 1_000], [$this->revenue, -1_000]]);
    $first = $this->builder->build($this->cash);
    settledEntry([[$this->cash, 300], [$this->revenue, -300]]);
    settledEntry([[$this->cash, -100], [$this->revenue, 100]]);

    $second = $this->builder->build($this->cash);

    expect($second->last_posting_id)->toBeGreaterThan($first->last_posting_id)
        ->and([$second->balance, $second->posting_count])->toBe([1_200, 3])
        ->and([$second->balance, $second->posting_count])
        ->toBe(fullRecomputation($this->cash, $second->last_posting_id))
        ->and(BalanceSnapshot::query()->where('account_id', $this->cash->id)->count())->toBe(2);
});

it('adds the tail to the previous snapshot rather than recomputing', function () {
    settledEntry([[$this->cash, 1_000], [$this->revenue, -1_000]]);
    DB::table('ledger_balance_snapshots')->insert([
        'account_id' => $this->cash->id,
        'last_posting_id' => max(postingIdsOf($this->cash)),
        'balance' => 7,
        'posting_count' => 9,
        'created_at' => now(),
    ]);
    settledEntry([[$this->cash, 300], [$this->revenue, -300]]);

    $snapshot = $this->builder->build($this->cash);

    expect([$snapshot->balance, $snapshot->posting_count])->toBe([307, 10]);
});

it('skips a tail shorter than min_tail unless told to ignore it', function () {
    config(['ledgerkit.snapshot.min_tail' => 3]);
    settledEntry([[$this->cash, 1_000], [$this->revenue, -1_000]]);
    settledEntry([[$this->cash, 1_000], [$this->revenue, -1_000]]);

    $outcome = $this->builder->attempt($this->cash);

    expect($outcome->snapshot)->toBeNull()
        ->and($outcome->tail)->toBe(2)
        ->and($outcome->skipReason)->toBe('tail 2 < min_tail 3')
        ->and($this->builder->build($this->cash, ignoreMinTail: true)?->balance)->toBe(2_000);
});

it('builds per account', function () {
    settledEntry([[$this->cash, 1_000], [$this->revenue, -1_000]]);

    $cash = $this->builder->build($this->cash);
    $revenue = $this->builder->build($this->revenue);

    expect($cash->balance)->toBe(1_000)
        ->and($revenue->balance)->toBe(-1_000)
        ->and($revenue->last_posting_id)->toBe(max(postingIdsOf($this->revenue)));
});

it('keeps balance equal to a full recomputation across builds and new postings', function () {
    for ($round = 1; $round <= 4; $round++) {
        settledEntry([[$this->cash, $round * 100], [$this->revenue, -$round * 100]]);
        settledEntry([[$this->cash, -$round * 7], [$this->revenue, $round * 7]]);
        $this->builder->build($this->cash);
        settledEntry([[$this->cash, $round], [$this->revenue, -$round]], ageSeconds: 5);

        $full = (int) DB::table('ledger_postings')->where('account_id', $this->cash->id)->sum('amount');

        expect(Ledger::balance($this->cash))->toBe($full)
            ->and(Ledger::balanceAsOf($this->cash, now()->addDay()))->toBe($full);
    }
});

it('throws unknown_account for a code that does not resolve', function () {
    expect(fn () => $this->builder->build('missing.account'))->toThrow(UnknownAccountException::class);
});

it('waits on the account row lock held by another connection', function () {
    settledEntry([[$this->cash, 1_000], [$this->revenue, -1_000]]);

    $name = config('ledgerkit.connection');
    config(["database.connections.{$name}_competitor" => config("database.connections.{$name}")]);
    $competitor = DB::connection("{$name}_competitor");
    $main = DB::connection($name);
    $pgsql = $main->getDriverName() === 'pgsql';

    // A share lock, not FOR UPDATE: the snapshot insert's own foreign key
    // check would wait on FOR UPDATE too, and the test would prove nothing.
    $competitor->beginTransaction();
    $competitor->table('ledger_accounts')->where('id', $this->cash->id)->sharedLock()->value('id');

    // Fail fast instead of blocking: a timeout here proves the builder queued
    // behind the competitor's lock on the account row.
    $main->statement($pgsql ? "SET lock_timeout = '200ms'" : 'SET SESSION innodb_lock_wait_timeout = 1');

    try {
        expect(fn () => $this->builder->build($this->cash))->toThrow(PDOException::class);
        expect(BalanceSnapshot::query()->count())->toBe(0);
    } finally {
        $competitor->rollBack();
        $main->statement($pgsql ? 'SET lock_timeout = 0' : 'SET SESSION innodb_lock_wait_timeout = 50');
    }

    expect($this->builder->build($this->cash)?->balance)->toBe(1_000);
});

it('waits for an open transaction that already posted into the account', function () {
    settledEntry([[$this->cash, 1_000], [$this->revenue, -1_000]]);

    $name = config('ledgerkit.connection');
    config(["database.connections.{$name}_competitor" => config("database.connections.{$name}")]);
    $competitor = DB::connection("{$name}_competitor");
    $main = DB::connection($name);
    $pgsql = $main->getDriverName() === 'pgsql';

    // A writer that posted into the account long enough ago to pass the
    // safety window, and has not committed. Its insert holds a key share lock
    // on the account row through the foreign key; the builder's row lock must
    // wait for it, or the boundary could pass over its posting for good.
    $competitor->beginTransaction();
    $createdAt = now()->subHour()->format('Y-m-d H:i:s');
    $entryId = (string) Str::ulid();
    $competitor->table('ledger_entries')->insert(['id' => $entryId, 'posted_at' => $createdAt, 'created_at' => $createdAt]);
    foreach ([[$this->cash, 500], [$this->revenue, -500]] as [$account, $amount]) {
        $competitor->table('ledger_postings')->insert([
            'entry_id' => $entryId,
            'account_id' => $account->id,
            'currency' => $account->currency,
            'amount' => $amount,
            'posted_at' => $createdAt,
            'created_at' => $createdAt,
        ]);
    }

    $main->statement($pgsql ? "SET lock_timeout = '200ms'" : 'SET SESSION innodb_lock_wait_timeout = 1');

    try {
        expect(fn () => $this->builder->build($this->cash))->toThrow(PDOException::class);
    } finally {
        $main->statement($pgsql ? 'SET lock_timeout = 0' : 'SET SESSION innodb_lock_wait_timeout = 50');
        $competitor->commit();
    }

    expect($this->builder->build($this->cash)?->balance)->toBe(1_500);
});

it('sees a snapshot another connection built after the caller transaction first read', function () {
    settledEntry([[$this->cash, 500], [$this->revenue, -500]]);

    $name = config('ledgerkit.connection');
    config(["database.connections.{$name}_competitor" => config("database.connections.{$name}")]);

    $outcome = DB::connection($name)->transaction(function () use ($name) {
        // The first read fixes the transaction's snapshot on MySQL.
        expect(BalanceSnapshot::query()->count())->toBe(0);

        config(['ledgerkit.connection' => "{$name}_competitor"]);

        try {
            expect(app(SnapshotBuilder::class)->build($this->cash))->not->toBeNull();
        } finally {
            config(['ledgerkit.connection' => $name]);
        }

        return $this->builder->attempt($this->cash);
    });

    expect($outcome->snapshot)->toBeNull()
        ->and(BalanceSnapshot::query()->where('account_id', $this->cash->id)->count())->toBe(1)
        ->and(Ledger::balance($this->cash))->toBe(500);
});
