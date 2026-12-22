<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LedgerKit\AccountType;
use LedgerKit\Exceptions\IdempotencyConflictException;
use LedgerKit\Exceptions\InvalidEntryException;
use LedgerKit\Exceptions\UnbalancedEntryException;
use LedgerKit\Exceptions\UnknownAccountException;
use LedgerKit\Facades\Ledger;
use LedgerKit\Models\Entry;
use LedgerKit\Models\Posting;
use LedgerKit\PostedEntry;

function postAccounts(): void
{
    Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');
    Ledger::createAccount('revenue.subscriptions', 'Subscriptions', AccountType::Income, 'USD');
    Ledger::createAccount('fees.card', 'Card fees', AccountType::Expense, 'USD');
    Ledger::createAccount('cash.eur', 'Cash EUR', AccountType::Asset, 'EUR');
    Ledger::createAccount('revenue.eur', 'Revenue EUR', AccountType::Income, 'EUR');
}

function invoicePayment(?string $key = null, int $amount = 10_000)
{
    $draft = Ledger::entry()
        ->debit('cash.main', $amount)
        ->credit('revenue.subscriptions', $amount)
        ->describe('invoice 4411 paid')
        ->externalRef('invoice:4411')
        ->actor('system:billing');

    return $key === null ? $draft : $draft->withIdempotencyKey($key);
}

it('writes the entry and its postings and returns them', function () {
    postAccounts();

    $result = invoicePayment()->post();

    expect($result)->toBeInstanceOf(PostedEntry::class)
        ->and($result->replayed)->toBeFalse()
        ->and($result->entry->exists)->toBeTrue()
        ->and($result->entry->description)->toBe('invoice 4411 paid')
        ->and($result->entry->external_ref)->toBe('invoice:4411')
        ->and($result->entry->actor)->toBe('system:billing')
        ->and($result->entry->idempotency_key)->toBeNull()
        ->and($result->entry->idempotency_fingerprint)->toBeNull()
        ->and($result->postings->pluck('amount')->all())->toBe([10_000, -10_000])
        ->and($result->postings->pluck('entry_id')->unique()->all())->toBe([$result->entry->id])
        ->and(Ledger::balance('cash.main'))->toBe(10_000)
        ->and(Ledger::balance('revenue.subscriptions'))->toBe(-10_000);
});

it('writes multi-line and multi-currency entries that balance per currency', function () {
    postAccounts();

    $result = Ledger::entry()
        ->debit('cash.main', '97.10')
        ->debit('fees.card', '2.90')
        ->credit('revenue.subscriptions', '100.00')
        ->debit('cash.eur', 500)
        ->credit('revenue.eur', 500)
        ->post();

    expect($result->postings)->toHaveCount(5)
        ->and(Ledger::balance('cash.main'))->toBe(9_710)
        ->and(Ledger::balance('fees.card'))->toBe(290)
        ->and(Ledger::balance('revenue.eur'))->toBe(-500);
});

it('writes nothing for a draft that fails validation', function (Closure $draft, string $exception) {
    postAccounts();

    expect(fn () => $draft()->post())->toThrow($exception);

    expect(Entry::query()->count())->toBe(0)
        ->and(Posting::query()->count())->toBe(0);
})->with([
    'unbalanced' => [fn () => Ledger::entry()->debit('cash.main', 100)->credit('revenue.subscriptions', 99), UnbalancedEntryException::class],
    'one line' => [fn () => Ledger::entry()->debit('cash.main', 100), UnbalancedEntryException::class],
    'unknown account' => [fn () => Ledger::entry()->debit('cash.main', 100)->credit('nope', 100), UnknownAccountException::class],
]);

it('logs each posted entry without its lines', function () {
    postAccounts();
    Log::spy();

    $result = invoicePayment()->post();

    Log::shouldHaveReceived('info')->with('ledger.entry_posted', [
        'entry_id' => $result->entry->id,
        'line_count' => 2,
        'currencies' => 'USD',
    ])->once();
});

it('returns the original entry when a retry carries the same key and lines', function () {
    postAccounts();

    $first = invoicePayment('invoice-4411-payment')->post();
    $retry = invoicePayment('invoice-4411-payment')->post();

    expect($first->replayed)->toBeFalse()
        ->and($retry->replayed)->toBeTrue()
        ->and($retry->entry->id)->toBe($first->entry->id)
        ->and($retry->postings->pluck('id')->all())->toBe($first->postings->pluck('id')->all())
        ->and(Entry::query()->count())->toBe(1)
        ->and(Posting::query()->count())->toBe(2)
        ->and(Ledger::balance('cash.main'))->toBe(10_000);
});

it('ignores line order, metadata and posted_at when matching a retry', function () {
    postAccounts();

    $first = invoicePayment('key-1')->post();

    $retry = Ledger::entry()
        ->credit('revenue.subscriptions', '100.00')
        ->debit('cash.main', 10_000)
        ->describe('retried from the webhook')
        ->postedAt(new DateTimeImmutable('2026-02-01 00:00:00'))
        ->withIdempotencyKey('key-1')
        ->post();

    expect($retry->replayed)->toBeTrue()
        ->and($retry->entry->id)->toBe($first->entry->id)
        ->and($retry->entry->description)->toBe('invoice 4411 paid');
});

it('refuses the same key with different lines and writes nothing', function (Closure $changed) {
    postAccounts();

    $first = invoicePayment('key-1')->post();
    Log::spy();

    try {
        $changed()->withIdempotencyKey('key-1')->post();
        $this->fail('Expected an idempotency conflict.');
    } catch (IdempotencyConflictException $e) {
        expect($e->errorCode())->toBe('idempotency_conflict')
            ->and($e->context()['idempotency_key'])->toBe('key-1')
            ->and($e->context()['stored_fingerprint'])->toBe($first->entry->idempotency_fingerprint)
            ->and($e->context()['attempted_fingerprint'])->not->toBe($first->entry->idempotency_fingerprint);
    }

    Log::shouldHaveReceived('warning')->withArgs(fn (string $event) => $event === 'ledger.idempotency_conflict')->once();

    expect(Entry::query()->count())->toBe(1)
        ->and(Posting::query()->count())->toBe(2);
})->with([
    'another amount' => [fn () => invoicePayment(amount: 10_001)],
    'another account' => [fn () => Ledger::entry()->debit('fees.card', 10_000)->credit('revenue.subscriptions', 10_000)],
    'another currency' => [fn () => Ledger::entry()->debit('cash.eur', 10_000)->credit('revenue.eur', 10_000)],
    'an extra line' => [fn () => Ledger::entry()->debit('cash.main', 9_000)->debit('fees.card', 1_000)->credit('revenue.subscriptions', 10_000)],
]);

it('stores the key and the fingerprint of its lines', function () {
    postAccounts();

    $entry = invoicePayment('key-1')->post()->entry;

    expect($entry->idempotency_key)->toBe('key-1')
        ->and($entry->idempotency_fingerprint)->toMatch('/^[0-9a-f]{64}$/');
});

it('validates the idempotency key length', function (string $key) {
    expect(fn () => Ledger::entry()->withIdempotencyKey($key))->toThrow(InvalidEntryException::class);
})->with(['empty' => [''], 'too long' => [str_repeat('k', 192)]]);

it('replays inside a caller transaction without breaking it', function () {
    postAccounts();
    invoicePayment('key-1')->post();

    $connection = DB::connection(config('ledgerkit.connection'));

    $replayed = $connection->transaction(function () {
        $retry = invoicePayment('key-1')->post();

        // The failed insert ran in a savepoint, so the transaction still works.
        Ledger::entry()->debit('cash.eur', 100)->credit('revenue.eur', 100)->post();

        return $retry->replayed;
    });

    expect($replayed)->toBeTrue()
        ->and(Entry::query()->count())->toBe(2)
        ->and(Ledger::balance('cash.eur'))->toBe(100);
});

it('replays a key another connection committed after the caller transaction first read', function () {
    postAccounts();

    $name = config('ledgerkit.connection');
    config(["database.connections.{$name}_competitor" => config("database.connections.{$name}")]);

    $retry = DB::connection($name)->transaction(function () use ($name) {
        // The first read fixes the transaction's snapshot on MySQL.
        expect(Entry::query()->count())->toBe(0);

        config(['ledgerkit.connection' => "{$name}_competitor"]);

        try {
            invoicePayment('key-1')->post();
        } finally {
            config(['ledgerkit.connection' => $name]);
        }

        return invoicePayment('key-1')->post();
    });

    expect($retry->replayed)->toBeTrue()
        ->and($retry->postings)->toHaveCount(2)
        ->and(Entry::query()->count())->toBe(1);
});

it('keeps drafts immutable when a key is added', function () {
    postAccounts();

    $plain = invoicePayment();
    $keyed = $plain->withIdempotencyKey('key-1');

    expect($plain->idempotencyKey())->toBeNull()
        ->and($keyed->idempotencyKey())->toBe('key-1')
        ->and($keyed->compile()['entry']['description'])->toBe('invoice 4411 paid');
});

it('treats keys that differ only in case or trailing spaces as distinct', function (string $other) {
    postAccounts();

    $first = invoicePayment('abc')->post();
    $second = invoicePayment($other, amount: 2_500)->post();

    expect($second->replayed)->toBeFalse()
        ->and($second->entry->id)->not->toBe($first->entry->id)
        ->and($second->entry->idempotency_key)->toBe($other)
        ->and(Entry::query()->count())->toBe(2);

    // A retry of each key still replays its own entry, not the other one.
    expect(invoicePayment('abc')->post()->entry->id)->toBe($first->entry->id)
        ->and(invoicePayment($other, amount: 2_500)->post()->entry->id)->toBe($second->entry->id);
})->with(['upper case' => ['ABC'], 'trailing space' => ['abc ']]);
