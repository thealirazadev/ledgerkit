<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LedgerKit\AccountType;
use LedgerKit\Facades\Ledger;

/**
 * These tests bypass the library on purpose: their subject is what the database
 * does when something writes money rows without going through LedgerService.
 */
function rawAccount(array $overrides = []): void
{
    DB::table('ledger_accounts')->insert(array_merge([
        'code' => 'raw.'.Str::random(8),
        'name' => 'Raw account',
        'type' => 'asset',
        'currency' => 'USD',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

function rawEntry(array $overrides = []): string
{
    $id = (string) Str::ulid();

    DB::table('ledger_entries')->insert(array_merge([
        'id' => $id,
        'posted_at' => now(),
        'created_at' => now(),
    ], $overrides));

    return $id;
}

/**
 * One entry with one posting, in a single transaction, so a rejected posting
 * rolls its entry back with it and the failure under test is the posting's.
 */
function rawPosting(array $overrides = []): void
{
    DB::transaction(function () use ($overrides) {
        DB::table('ledger_postings')->insert(array_merge([
            'entry_id' => rawEntry(),
            'currency' => 'USD',
            'amount' => 100,
            'posted_at' => now(),
            'created_at' => now(),
        ], $overrides));
    });
}

/**
 * A complete, balanced entry (+100 / -100 on one account) committed as a
 * unit, which is what PostgreSQL's commit-time balance check requires.
 */
function rawBalancedEntry(int $accountId, array $entryOverrides = []): string
{
    return DB::transaction(function () use ($accountId, $entryOverrides) {
        $id = rawEntry($entryOverrides);

        foreach ([100, -100] as $amount) {
            DB::table('ledger_postings')->insert([
                'entry_id' => $id,
                'account_id' => $accountId,
                'currency' => 'USD',
                'amount' => $amount,
                'posted_at' => now(),
                'created_at' => now(),
            ]);
        }

        return $id;
    });
}

it('rejects a raw account row with a malformed currency', function (string $currency) {
    expect(fn () => rawAccount(['currency' => $currency]))->toThrow(QueryException::class);
})->with([
    'lowercase' => 'usd',
    'two letters' => 'US',
    'digits' => 'US1',
]);

it('rejects a raw account row with an unknown type', function () {
    expect(fn () => rawAccount(['type' => 'revenue']))->toThrow(QueryException::class);
});

it('accepts a raw account row that satisfies both checks', function () {
    rawAccount(['code' => 'raw.valid', 'type' => 'liability', 'currency' => 'EUR']);

    expect(DB::table('ledger_accounts')->where('code', 'raw.valid')->count())->toBe(1);
});

it('rejects a raw posting whose currency differs from its account', function () {
    $account = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');

    expect(fn () => rawPosting(['account_id' => $account->id, 'currency' => 'EUR']))
        ->toThrow(QueryException::class, 'ledger_postings_account_currency_foreign');
});

it('rejects a raw posting with a zero amount', function () {
    $account = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');

    expect(fn () => rawPosting(['account_id' => $account->id, 'amount' => 0]))
        ->toThrow(QueryException::class, 'ledger_postings_amount_check');
});

it('rejects a raw posting against an account that does not exist', function () {
    expect(fn () => rawPosting(['account_id' => 987654321]))
        ->toThrow(QueryException::class, 'ledger_postings_account_currency_foreign');
});

it('accepts a raw balanced entry in the account currency', function () {
    $account = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');

    rawBalancedEntry($account->id);

    expect(DB::table('ledger_postings')->where('account_id', $account->id)->count())->toBe(2);
});

it('rejects a second entry with the same idempotency key', function () {
    $account = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');

    $insert = fn () => rawBalancedEntry($account->id, ['idempotency_key' => 'invoice-4411']);

    $insert();

    expect($insert)->toThrow(QueryException::class, 'idempotency_key');
    expect(DB::table('ledger_entries')->count())->toBe(1);
});

it('rejects a second entry reversing the same entry', function () {
    $account = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');
    $original = rawBalancedEntry($account->id);

    $insert = fn () => rawBalancedEntry($account->id, ['reverses_entry_id' => $original]);

    $insert();

    expect($insert)->toThrow(QueryException::class, 'reverses_entry_id');
    expect(DB::table('ledger_entries')->count())->toBe(2);
});
