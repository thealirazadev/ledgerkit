<?php

namespace LedgerKit\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A cached balance: the sum and count of an account's postings with
 * id <= last_posting_id. Postings stay the truth; snapshots can be deleted and
 * rebuilt at any time, and ledger:verify re-proves every latest one.
 *
 * @property int $id
 * @property int $account_id
 * @property int $last_posting_id
 * @property int $balance
 * @property int $posting_count
 * @property Carbon $created_at
 */
class BalanceSnapshot extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ledger_balance_snapshots';

    protected $fillable = ['account_id', 'last_posting_id', 'balance', 'posting_count'];

    protected $casts = [
        'account_id' => 'integer',
        'last_posting_id' => 'integer',
        'balance' => 'integer',
        'posting_count' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('ledgerkit.connection');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
