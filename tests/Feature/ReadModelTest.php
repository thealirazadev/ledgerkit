<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LedgerKit\AccountType;
use LedgerKit\Exceptions\ImmutableRecordException;
use LedgerKit\Facades\Ledger;
use LedgerKit\Models\Account;
use LedgerKit\Models\Entry;
use LedgerKit\Models\Posting;

/**
 * Raw, balanced entries in one transaction until the posting path lands.
 *
 * @param  list<array{0: Account, 1: int}>  $lines
 */
function readModelEntry(array $lines, ?string $reverses = null): string
{
    return DB::transaction(function () use ($lines, $reverses) {
        $id = (string) Str::ulid();

        DB::table('ledger_entries')->insert([
            'id' => $id,
            'description' => 'invoice 4411 paid',
            'reverses_entry_id' => $reverses,
            'posted_at' => '2026-01-15 10:00:00',
            'created_at' => '2026-01-15 10:00:05',
        ]);

        foreach ($lines as [$account, $amount]) {
            DB::table('ledger_postings')->insert([
                'entry_id' => $id,
                'account_id' => $account->id,
                'currency' => $account->currency,
                'amount' => $amount,
                'posted_at' => '2026-01-15 10:00:00',
                'created_at' => '2026-01-15 10:00:05',
            ]);
        }

        return $id;
    });
}

function ledgerSnapshotOfRows(): array
{
    return [
        DB::table('ledger_entries')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        DB::table('ledger_postings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ];
}

beforeEach(function () {
    $this->cash = Ledger::createAccount('cash.main', 'Main cash', AccountType::Asset, 'USD');
    $this->revenue = Ledger::createAccount('revenue.main', 'Revenue', AccountType::Income, 'USD');
    $this->entryId = readModelEntry([[$this->cash, 10_000], [$this->revenue, -10_000]]);
});

it('reads entries and postings with typed attributes', function () {
    $entry = Entry::query()->findOrFail($this->entryId);
    $posting = $entry->postings->first();

    expect($entry->id)->toBe($this->entryId)
        ->and($entry->description)->toBe('invoice 4411 paid')
        ->and($entry->posted_at)->toBeInstanceOf(Carbon::class)
        ->and($entry->posted_at->format('Y-m-d H:i:s'))->toBe('2026-01-15 10:00:00')
        ->and($entry->postings->pluck('amount')->all())->toBe([10_000, -10_000])
        ->and($posting->amount)->toBeInt()
        ->and($posting->account_id)->toBe($this->cash->id)
        ->and($posting->currency)->toBe('USD');
});

it('navigates the documented relations', function () {
    $reversalId = readModelEntry([[$this->cash, -10_000], [$this->revenue, 10_000]], reverses: $this->entryId);

    $entry = Entry::query()->with(['postings.account', 'reversal'])->findOrFail($this->entryId);
    $reversal = Entry::query()->findOrFail($reversalId);
    $posting = Posting::query()->where('entry_id', $this->entryId)->firstOrFail();

    expect($entry->postings->map(fn (Posting $p) => $p->account->code)->all())->toBe(['cash.main', 'revenue.main'])
        ->and($entry->reversal->id)->toBe($reversalId)
        ->and($entry->reversedEntry)->toBeNull()
        ->and($reversal->reversedEntry->id)->toBe($this->entryId)
        ->and($posting->entry->id)->toBe($this->entryId)
        ->and($this->cash->postings->pluck('amount')->all())->toBe([10_000, -10_000]);
});

it('refuses every write through the models before any SQL', function (Closure $write, string $operation) {
    $before = ledgerSnapshotOfRows();
    $statements = 0;

    // Reads are fine (destroy() loads before it deletes); writes must not run.
    DB::listen(function ($query) use (&$statements) {
        if (! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $statements++;
        }
    });

    // Load outside the counted window so only the write is measured.
    $entry = Entry::query()->findOrFail($this->entryId);
    $posting = $entry->postings->first();
    $statements = 0;

    try {
        $write($entry, $posting);
        $this->fail("Expected {$operation} to be refused.");
    } catch (ImmutableRecordException $e) {
        expect($e->errorCode())->toBe('immutable_record')
            ->and($e->context()['operation'])->toBe($operation)
            ->and($statements)->toBe(0);
    }

    expect(ledgerSnapshotOfRows())->toBe($before);
})->with([
    'entry save after change' => [function (Entry $entry) {
        $entry->description = 'rewritten';
        $entry->save();
    }, 'update'],
    'entry update' => [fn (Entry $entry) => $entry->update(['description' => 'rewritten']), 'update'],
    'entry delete' => [fn (Entry $entry) => $entry->delete(), 'delete'],
    'entry touch' => [fn (Entry $entry) => $entry->touch(), 'update'],
    'posting save after change' => [function (Entry $entry, Posting $posting) {
        $posting->amount = 1;
        $posting->save();
    }, 'update'],
    'posting update' => [fn (Entry $entry, Posting $posting) => $posting->update(['amount' => 1]), 'update'],
    'posting delete' => [fn (Entry $entry, Posting $posting) => $posting->delete(), 'delete'],
    'posting force delete' => [fn (Entry $entry, Posting $posting) => $posting->forceDelete(), 'delete'],
    'posting increment' => [fn (Entry $entry, Posting $posting) => $posting->increment('amount'), 'increment'],
    'posting decrement' => [fn (Entry $entry, Posting $posting) => $posting->decrement('amount', 5), 'decrement'],
    'new entry save' => [fn () => (new Entry)->forceFill(['description' => 'x'])->save(), 'insert'],
    'posting create' => [fn () => Posting::query()->forceCreate(['amount' => 1]), 'insert'],
    'query update' => [fn () => Posting::query()->where('amount', '>', 0)->update(['amount' => 1]), 'update'],
    'query delete' => [fn () => Entry::query()->whereKey('nope')->delete(), 'delete'],
    'query increment' => [fn () => Posting::query()->increment('amount'), 'increment'],
    'query increment each' => [fn () => Posting::query()->incrementEach(['amount' => 1]), 'incrementEach'],
    'query upsert' => [fn () => Posting::query()->upsert([['id' => 1, 'amount' => 1]], ['id']), 'upsert'],
    'query insert' => [fn () => Entry::query()->insert(['id' => 'x']), 'insert'],
    'query truncate' => [fn () => Posting::query()->truncate(), 'truncate'],
    'destroy' => [fn (Entry $entry) => Entry::destroy($entry->id), 'delete'],
]);

it('names the table and key it refused', function () {
    $entry = Entry::query()->findOrFail($this->entryId);

    expect(fn () => $entry->delete())->toThrow(
        ImmutableRecordException::class,
        'Rows in ledger_entries are immutable; delete is not allowed.'
    );

    try {
        $entry->delete();
    } catch (ImmutableRecordException $e) {
        expect($e->context())->toBe(['table' => 'ledger_entries', 'operation' => 'delete', 'key' => $this->entryId]);
    }
});

it('leaves accounts editable by name', function () {
    $this->cash->update(['name' => 'Cash on hand']);

    expect(Account::query()->where('code', 'cash.main')->value('name'))->toBe('Cash on hand');
});
