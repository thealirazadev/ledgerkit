<?php

use Illuminate\Support\Facades\Log;
use LedgerKit\AccountType;
use LedgerKit\Exceptions\AlreadyReversedException;
use LedgerKit\Exceptions\InvalidEntryException;
use LedgerKit\Facades\Ledger;
use LedgerKit\Models\Entry;
use LedgerKit\Models\Posting;

function reversibleEntry(): Entry
{
    Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');
    Ledger::createAccount('fees.card', 'Card fees', AccountType::Expense, 'USD');
    Ledger::createAccount('revenue.subscriptions', 'Subscriptions', AccountType::Income, 'USD');

    return Ledger::entry()
        ->debit('cash.main', 9_710)
        ->debit('fees.card', 290)
        ->credit('revenue.subscriptions', 10_000)
        ->describe('invoice 4411 paid')
        ->post()
        ->entry;
}

it('posts a negated copy that points at the original', function () {
    $original = reversibleEntry();

    $reversal = Ledger::reverse($original, actor: 'user:7');

    expect($reversal->entry->reverses_entry_id)->toBe($original->id)
        ->and($reversal->entry->description)->toBe("reversal of {$original->id}")
        ->and($reversal->entry->actor)->toBe('user:7')
        ->and($reversal->postings->pluck('amount')->all())->toBe([-9_710, -290, 10_000])
        ->and($reversal->postings->pluck('account_id')->all())
        ->toBe($original->postings()->get()->pluck('account_id')->all())
        ->and(Ledger::balance('cash.main'))->toBe(0)
        ->and(Ledger::balance('fees.card'))->toBe(0)
        ->and(Ledger::balance('revenue.subscriptions'))->toBe(0)
        ->and($original->fresh()->reversal->id)->toBe($reversal->entry->id);
});

it('takes the entry by id and a custom description', function () {
    $original = reversibleEntry();

    $reversal = Ledger::reverse($original->id, 'refund for ticket 88');

    expect($reversal->entry->description)->toBe('refund for ticket 88');
});

it('leaves the original entry untouched', function () {
    $original = reversibleEntry();
    $before = Posting::query()->where('entry_id', $original->id)->orderBy('id')->get()->toArray();

    Ledger::reverse($original);

    expect(Posting::query()->where('entry_id', $original->id)->orderBy('id')->get()->toArray())->toBe($before)
        ->and(Entry::query()->find($original->id)->description)->toBe('invoice 4411 paid');
});

it('reverses an entry only once', function () {
    $original = reversibleEntry();
    Ledger::reverse($original);

    try {
        Ledger::reverse($original);
        $this->fail('Expected already_reversed.');
    } catch (AlreadyReversedException $e) {
        expect($e->errorCode())->toBe('already_reversed')
            ->and($e->context())->toBe(['entry_id' => $original->id]);
    }

    expect(Entry::query()->count())->toBe(2);
});

it('turns a lost reversal race into already_reversed', function () {
    $original = reversibleEntry();
    Ledger::reverse($original);

    // The same write a racing caller makes after both passed the read: the
    // unique index on reverses_entry_id refuses it.
    $racing = Ledger::entry()
        ->credit('cash.main', 9_710)
        ->credit('fees.card', 290)
        ->debit('revenue.subscriptions', 10_000)
        ->reversing($original->id);

    expect(fn () => $racing->post())->toThrow(AlreadyReversedException::class);
    expect(Entry::query()->count())->toBe(2);
});

it('reverses a reversal to restore the original effect', function () {
    $original = reversibleEntry();
    $reversal = Ledger::reverse($original);

    $again = Ledger::reverse($reversal->entry);

    expect($again->entry->reverses_entry_id)->toBe($reversal->entry->id)
        ->and(Ledger::balance('cash.main'))->toBe(9_710)
        ->and(Ledger::balance('revenue.subscriptions'))->toBe(-10_000);
});

it('refuses an entry that does not exist', function () {
    reversibleEntry();

    expect(fn () => Ledger::reverse('01JZZZZZZZZZZZZZZZZZZZZZZZ'))->toThrow(InvalidEntryException::class)
        ->and(fn () => Ledger::reverse(new Entry))->toThrow(InvalidEntryException::class);
});

it('logs the reversal', function () {
    $original = reversibleEntry();
    Log::spy();

    $reversal = Ledger::reverse($original);

    Log::shouldHaveReceived('info')->with('ledger.entry_reversed', [
        'entry_id' => $original->id,
        'reversal_entry_id' => $reversal->entry->id,
    ])->once();
});
