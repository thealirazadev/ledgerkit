<?php

namespace LedgerKit;

use Illuminate\Support\Collection;
use LedgerKit\Models\Entry;
use LedgerKit\Models\Posting;

/**
 * What a post returns: the stored entry, its postings in insertion order, and
 * whether an earlier call with the same idempotency key had already posted it.
 */
final class PostedEntry
{
    /**
     * @param  Collection<int, Posting>  $postings
     */
    public function __construct(
        public readonly Entry $entry,
        public readonly Collection $postings,
        public readonly bool $replayed,
    ) {}
}
