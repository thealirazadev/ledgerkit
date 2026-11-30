<?php

namespace LedgerKit\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LedgerKit\Models\Concerns\Immutable;

/**
 * One journal entry. Read only: entries are appended by LedgerService and
 * never change; a correction is a new entry that reverses this one.
 *
 * @property string $id
 * @property string|null $idempotency_key
 * @property string|null $idempotency_fingerprint
 * @property string|null $description
 * @property string|null $external_ref
 * @property string|null $actor
 * @property string|null $reverses_entry_id
 * @property Carbon $posted_at
 * @property Carbon $created_at
 */
class Entry extends Model
{
    use Immutable;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $table = 'ledger_entries';

    protected $keyType = 'string';

    protected $casts = [
        'posted_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('ledgerkit.connection');
    }

    /** @return HasMany<Posting, $this> */
    public function postings(): HasMany
    {
        return $this->hasMany(Posting::class, 'entry_id')->orderBy('id');
    }

    /**
     * The entry this one reverses, when it is a reversal.
     *
     * @return BelongsTo<Entry, $this>
     */
    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    /**
     * The entry that reverses this one, if any; at most one can exist.
     *
     * @return HasOne<Entry, $this>
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_entry_id');
    }
}
