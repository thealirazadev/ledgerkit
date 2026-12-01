<?php

namespace LedgerKit;

use LedgerKit\Models\Account;
use LedgerKit\Models\BalanceSnapshot;

/**
 * What one SnapshotBuilder run did for one account: the snapshot it wrote, or
 * why it wrote nothing.
 *
 * @internal
 */
final class SnapshotOutcome
{
    private function __construct(
        public readonly Account $account,
        public readonly ?BalanceSnapshot $snapshot,
        public readonly int $tail,
        public readonly ?string $skipReason,
    ) {}

    public static function built(Account $account, BalanceSnapshot $snapshot, int $tail): self
    {
        return new self($account, $snapshot, $tail, null);
    }

    public static function skipped(Account $account, int $tail, string $reason): self
    {
        return new self($account, null, $tail, $reason);
    }
}
