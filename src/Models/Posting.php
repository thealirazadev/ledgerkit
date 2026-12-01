<?php

namespace LedgerKit\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LedgerKit\Models\Concerns\Immutable;

/**
 * One line of an entry: signed minor units, debit positive. Read only.
 *
 * @property int $id
 * @property string $entry_id
 * @property int $account_id
 * @property string $currency
 * @property int $amount
 * @property Carbon $posted_at
 * @property Carbon $created_at
 */
class Posting extends Model
{
    use Immutable;

    public const UPDATED_AT = null;

    protected $table = 'ledger_postings';

    protected $casts = [
        'account_id' => 'integer',
        'amount' => 'integer',
        'posted_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('ledgerkit.connection');
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'entry_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
