<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LedgerKit\AccountType;
use LedgerKit\Exceptions\UnsupportedDriverException;
use LedgerKit\Facades\Ledger;
use LedgerKit\Models\Account;

/*
 * These writes skip LedgerService and the Account model guard on purpose: the
 * subject is what PostgreSQL does when something bypasses the library.
 */

beforeEach(function () {
    if (DB::connection(config('ledgerkit.connection'))->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('The account guards are PostgreSQL only.');
    }
});

it('rejects a raw change to a write once account column', function (string $column, string $value) {
    $account = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');

    expect(fn () => DB::table('ledger_accounts')->where('id', $account->id)->update([$column => $value]))
        ->toThrow(QueryException::class, 'write once');

    $stored = DB::table('ledger_accounts')->where('id', $account->id)->first();

    expect($stored->code)->toBe('cash.main')
        ->and($stored->type)->toBe('asset')
        ->and($stored->currency)->toBe('USD');
})->with([
    'code' => ['code', 'cash.other'],
    'type' => ['type', 'liability'],
    'currency' => ['currency', 'EUR'],
]);

it('rejects the update paths that skip model events', function () {
    $account = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');

    expect(fn () => Account::query()->whereKey($account->id)->update(['type' => AccountType::Liability]))
        ->toThrow(QueryException::class, 'write once');

    expect(fn () => $account->forceFill(['currency' => 'EUR'])->saveQuietly())
        ->toThrow(QueryException::class, 'write once');

    expect(Ledger::account('cash.main')->currency)->toBe('USD')
        ->and(Ledger::account('cash.main')->type)->toBe(AccountType::Asset);
});

it('still lets a raw update rename an account', function () {
    $account = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');

    DB::table('ledger_accounts')->where('id', $account->id)->update(['name' => 'Operating cash', 'updated_at' => now()]);

    expect(Ledger::account('cash.main')->name)->toBe('Operating cash');
});

it('rejects a raw account row whose code breaks the documented format', function (string $code) {
    expect(fn () => DB::table('ledger_accounts')->insert([
        'code' => $code,
        'name' => 'Raw account',
        'type' => 'asset',
        'currency' => 'USD',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class, 'ledger_accounts_code_check');

    expect(DB::table('ledger_accounts')->count())->toBe(0);
})->with([
    'trailing newline' => "cash.main\n",
    'uppercase' => 'Cash.Main',
    'space' => 'cash main',
    'empty' => '',
]);

it('rejects an entry that reverses itself', function () {
    $id = (string) Str::ulid();

    expect(fn () => DB::transaction(fn () => DB::table('ledger_entries')->insert([
        'id' => $id,
        'reverses_entry_id' => $id,
        'posted_at' => now(),
        'created_at' => now(),
    ])))->toThrow(QueryException::class, 'ledger_entries_not_self_reversing_check');

    expect(DB::table('ledger_entries')->count())->toBe(0);
});

it('drops the guards on rollback', function () {
    $this->artisan('migrate:rollback')->run();

    $functions = DB::select("SELECT 1 FROM pg_proc WHERE proname = 'ledgerkit_account_write_once'");

    expect($functions)->toBe([]);
});

it('refuses to run on an unsupported driver', function () {
    config(['ledgerkit.connection' => 'sqlite_unsupported']);

    $migration = require dirname(__DIR__, 2).'/database/migrations/0005_create_ledger_account_guards.php';

    expect(fn () => $migration->up())->toThrow(UnsupportedDriverException::class);
});
