<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LedgerKit\AccountType;
use LedgerKit\Facades\Ledger;
use LedgerKit\Models\Account;

/**
 * These tests write money rows with raw SQL on purpose: their subject is what
 * PostgreSQL itself does when a writer bypasses the library. MySQL cannot
 * express a commit-time check, and its immutability triggers are not part of
 * this migration, so the whole file is PostgreSQL only.
 *
 * QueryException extends PDOException, so the commit-time cases assert on
 * PDOException: that is what COMMIT surfaces.
 */
beforeEach(function () {
    if (DB::connection(config('ledgerkit.connection'))->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Engine-level ledger triggers are PostgreSQL only; see docs/architecture.md.');
    }

    $this->usd = Ledger::createAccount('cash.usd', 'Cash USD', AccountType::Asset, 'USD');
    $this->usdIncome = Ledger::createAccount('income.usd', 'Income USD', AccountType::Income, 'USD');
    $this->eur = Ledger::createAccount('cash.eur', 'Cash EUR', AccountType::Asset, 'EUR');
    $this->eurIncome = Ledger::createAccount('income.eur', 'Income EUR', AccountType::Income, 'EUR');
});

function enforcementEntry(): string
{
    $id = (string) Str::ulid();

    DB::table('ledger_entries')->insert([
        'id' => $id,
        'description' => 'raw write',
        'posted_at' => '2026-01-15 10:00:00',
        'created_at' => '2026-01-15 10:00:00',
    ]);

    return $id;
}

/**
 * @param  list<array{0: Account, 1: int}>  $lines
 */
function enforcementPostings(string $entryId, array $lines): void
{
    DB::table('ledger_postings')->insert(array_map(fn (array $line) => [
        'entry_id' => $entryId,
        'account_id' => $line[0]->id,
        'currency' => $line[0]->currency,
        'amount' => $line[1],
        'posted_at' => '2026-01-15 10:00:00',
        'created_at' => '2026-01-15 10:00:00',
    ], $lines));
}

/**
 * @param  list<array{0: Account, 1: int}>  $lines
 */
function commitRawEntry(array $lines): string
{
    return DB::transaction(function () use ($lines) {
        $id = enforcementEntry();

        if ($lines !== []) {
            enforcementPostings($id, $lines);
        }

        return $id;
    });
}

function ledgerRowCounts(): array
{
    return [DB::table('ledger_entries')->count(), DB::table('ledger_postings')->count()];
}

it('commits a balanced raw entry', function () {
    $id = commitRawEntry([[$this->usd, 2_500], [$this->usdIncome, -2_500]]);

    expect(DB::table('ledger_postings')->where('entry_id', $id)->count())->toBe(2);
});

it('commits a raw entry balanced in each of several currencies', function () {
    commitRawEntry([
        [$this->usd, 1_000], [$this->usdIncome, -1_000],
        [$this->eur, 700], [$this->eurIncome, -300], [$this->eurIncome, -400],
    ]);

    expect(ledgerRowCounts())->toBe([1, 5]);
});

it('aborts the commit of an unbalanced raw entry and keeps nothing', function () {
    // The violation is raised by COMMIT itself, which Laravel does not wrap in
    // a QueryException; callers see the driver's PDOException (SQLSTATE 23514).
    expect(fn () => commitRawEntry([[$this->usd, 1_000], [$this->usdIncome, -500]]))
        ->toThrow(PDOException::class, 'does not balance in USD: postings sum to 500 instead of 0');

    expect(ledgerRowCounts())->toBe([0, 0]);
});

it('reports a commit-time violation as a check violation', function () {
    try {
        commitRawEntry([[$this->usd, 1_000], [$this->usdIncome, -999]]);
        $this->fail('Expected the commit to be aborted.');
    } catch (PDOException $e) {
        expect($e->getCode())->toBe('23514');
    }
});

it('checks each currency of a multi-currency entry on its own', function () {
    // Sums to zero overall, but neither currency balances.
    expect(fn () => commitRawEntry([[$this->usd, 1_000], [$this->eurIncome, -1_000]]))
        ->toThrow(PDOException::class, 'does not balance in EUR: postings sum to -1000 instead of 0');

    expect(ledgerRowCounts())->toBe([0, 0]);
});

it('aborts the commit of a raw entry with fewer than two postings', function (int $count) {
    $lines = array_slice([[$this->usd, 1_000]], 0, $count);

    expect(fn () => commitRawEntry($lines))
        ->toThrow(PDOException::class, "has {$count} posting(s); an entry needs at least 2");

    expect(ledgerRowCounts())->toBe([0, 0]);
})->with([0, 1]);

it('aborts an autocommitted entry that has no postings', function () {
    expect(fn () => enforcementEntry())->toThrow(PDOException::class, 'has 0 posting(s)');

    expect(ledgerRowCounts())->toBe([0, 0]);
});

it('checks at commit, not per statement', function () {
    DB::transaction(function () {
        $id = enforcementEntry();

        // Unbalanced on its own; legal because the other side follows before commit.
        enforcementPostings($id, [[$this->usd, 4_000]]);
        enforcementPostings($id, [[$this->usdIncome, -4_000]]);
    });

    expect(ledgerRowCounts())->toBe([1, 2]);
});

it('rejects a later posting that unbalances an already committed entry', function () {
    $id = commitRawEntry([[$this->usd, 2_500], [$this->usdIncome, -2_500]]);

    expect(fn () => DB::transaction(fn () => enforcementPostings($id, [[$this->usd, 1]])))
        ->toThrow(PDOException::class, 'does not balance in USD');

    expect(ledgerRowCounts())->toBe([1, 2]);
});

it('refuses to update or delete a posting', function () {
    $id = commitRawEntry([[$this->usd, 2_500], [$this->usdIncome, -2_500]]);
    $postings = fn () => DB::table('ledger_postings')->where('entry_id', $id);

    expect(fn () => $postings()->where('amount', 2_500)->update(['amount' => 9_999]))
        ->toThrow(QueryException::class, 'UPDATE on ledger_postings is not allowed');

    expect(fn () => $postings()->delete())
        ->toThrow(QueryException::class, 'DELETE on ledger_postings is not allowed');

    expect($postings()->orderBy('id')->pluck('amount')->map(fn ($amount) => (int) $amount)->all())
        ->toBe([2_500, -2_500]);
});

it('refuses to update or delete an entry', function () {
    $id = commitRawEntry([[$this->usd, 2_500], [$this->usdIncome, -2_500]]);
    $entry = fn () => DB::table('ledger_entries')->where('id', $id);

    expect(fn () => $entry()->update(['description' => 'rewritten']))
        ->toThrow(QueryException::class, 'UPDATE on ledger_entries is not allowed');

    expect(fn () => $entry()->delete())
        ->toThrow(QueryException::class, 'DELETE on ledger_entries is not allowed');

    expect($entry()->value('description'))->toBe('raw write');
});

it('indexes postings by entry for the commit-time check', function () {
    $indexes = collect(DB::select(
        "SELECT indexname FROM pg_indexes WHERE tablename = 'ledger_postings'"
    ))->pluck('indexname');

    expect($indexes)->toContain('ledger_postings_entry_id_index');
});

it('removes its triggers and functions on rollback and reapplies cleanly', function () {
    // Two steps: the binary idempotency key migration, then the triggers.
    $this->artisan('migrate:rollback', ['--step' => 2])->assertExitCode(0);

    $functions = fn () => collect(DB::select(
        "SELECT proname FROM pg_proc WHERE proname LIKE 'ledger\\_%'"
    ))->pluck('proname')->all();

    expect($functions())->toBe([]);

    // Without the triggers a lone posting is accepted again.
    commitRawEntry([[$this->usd, 1]]);

    $this->artisan('migrate:fresh')->assertExitCode(0);
    $this->artisan('migrate:fresh')->assertExitCode(0);

    expect($functions())->toHaveCount(3);
});
