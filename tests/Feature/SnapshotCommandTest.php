<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LedgerKit\AccountType;
use LedgerKit\Facades\Ledger;
use LedgerKit\Models\Account;
use LedgerKit\Models\BalanceSnapshot;

/**
 * @param  list<array{0: Account, 1: int}>  $lines
 */
function commandEntry(array $lines): void
{
    DB::transaction(function () use ($lines) {
        $id = (string) Str::ulid();
        $at = now()->subHour()->format('Y-m-d H:i:s');

        DB::table('ledger_entries')->insert(['id' => $id, 'posted_at' => $at, 'created_at' => $at]);

        foreach ($lines as [$account, $amount]) {
            DB::table('ledger_postings')->insert([
                'entry_id' => $id,
                'account_id' => $account->id,
                'currency' => $account->currency,
                'amount' => $amount,
                'posted_at' => $at,
                'created_at' => $at,
            ]);
        }
    });
}

beforeEach(function () {
    config(['ledgerkit.snapshot.min_tail' => 2]);
});

it('says so on an empty ledger', function () {
    $this->artisan('ledger:snapshot')
        ->expectsOutputToContain('connection: ')
        ->expectsOutputToContain('no ledger accounts; nothing to snapshot')
        ->expectsOutputToContain('snapshots written: 0')
        ->assertExitCode(0);
});

it('builds qualifying accounts and reports the others as skipped', function () {
    $cash = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');
    $revenue = Ledger::createAccount('revenue.main', 'Revenue', AccountType::Income, 'USD');
    $fees = Ledger::createAccount('fees.stripe', 'Card fees', AccountType::Expense, 'USD');

    commandEntry([[$cash, 10_000], [$revenue, -10_000]]);
    commandEntry([[$cash, 2_500], [$revenue, -2_500]]);
    commandEntry([[$fees, 290], [$cash, -290]]);

    $boundary = (int) DB::table('ledger_postings')->where('account_id', $cash->id)->max('id');

    $this->artisan('ledger:snapshot')
        ->expectsOutputToContain("cash.main     boundary {$boundary}  balance 12210  (tail was 3 postings)")
        ->expectsOutputToContain('revenue.main  boundary')
        ->expectsOutputToContain('fees.stripe   skipped (tail 1 < min_tail 2)')
        ->expectsOutputToContain('snapshots written: 2')
        ->assertExitCode(0);

    expect(BalanceSnapshot::query()->count())->toBe(2);
});

it('is idempotent and says why a re-run writes nothing', function () {
    $cash = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');
    $revenue = Ledger::createAccount('revenue.main', 'Revenue', AccountType::Income, 'USD');
    commandEntry([[$cash, 100], [$revenue, -100]]);
    commandEntry([[$cash, 100], [$revenue, -100]]);

    $this->artisan('ledger:snapshot')->assertExitCode(0);

    $this->artisan('ledger:snapshot')
        ->expectsOutputToContain('cash.main     skipped (no postings older than 300s past boundary')
        ->expectsOutputToContain('snapshots written: 0')
        ->assertExitCode(0);

    expect(BalanceSnapshot::query()->count())->toBe(2);
});

it('ignores min_tail with --force and limits the run with --account', function () {
    $cash = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');
    $revenue = Ledger::createAccount('revenue.main', 'Revenue', AccountType::Income, 'USD');
    commandEntry([[$cash, 700], [$revenue, -700]]);

    $this->artisan('ledger:snapshot', ['--account' => 'cash.main'])
        ->expectsOutputToContain('cash.main  skipped (tail 1 < min_tail 2)')
        ->doesntExpectOutputToContain('revenue.main')
        ->assertExitCode(0);

    $this->artisan('ledger:snapshot', ['--account' => 'cash.main', '--force' => true])
        ->expectsOutputToContain('balance 700  (tail was 1 postings)')
        ->expectsOutputToContain('snapshots written: 1')
        ->assertExitCode(0);

    expect(BalanceSnapshot::query()->pluck('account_id')->all())->toBe([$cash->id]);
});

it('exits with a usage error for an unknown account', function () {
    $this->artisan('ledger:snapshot', ['--account' => 'missing.account'])
        ->expectsOutputToContain('error [unknown_account]: No ledger account with code [missing.account].')
        ->assertExitCode(2);
});
