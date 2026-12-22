<?php

namespace LedgerKit;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use LedgerKit\Exceptions\UnknownAccountException;
use LedgerKit\Models\Account;
use LedgerKit\Models\BalanceSnapshot;
use LedgerKit\Support\ExactInteger;
use OverflowException;

/**
 * Appends balance snapshots so Ledger::balance() does not have to sum an
 * account's whole history.
 *
 * Safety window assumption: a snapshot boundary only covers postings older
 * than `ledgerkit.snapshot.safety_window_seconds`. Posting ids are taken at
 * insert but become visible at commit, so a younger id can commit before an
 * older one; a boundary at the newest visible id could skip the older one
 * forever. The window keeps the boundary behind any write still in flight,
 * which holds as long as no transaction writing ledger rows lives longer
 * than the window.
 */
class SnapshotBuilder
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * Builds at most one new snapshot for the account and returns it, or null
     * when nothing qualified: no postings older than the safety window past
     * the last boundary, or fewer of them than `snapshot.min_tail` (unless
     * $ignoreMinTail). Idempotent and append only.
     *
     * @throws UnknownAccountException|OverflowException
     */
    public function build(Account|string $account, bool $ignoreMinTail = false): ?BalanceSnapshot
    {
        return $this->attempt($account, $ignoreMinTail)->snapshot;
    }

    /**
     * build() with the reason a run wrote nothing, for ledger:snapshot.
     *
     * @internal
     *
     * @throws UnknownAccountException|OverflowException
     */
    public function attempt(Account|string $account, bool $ignoreMinTail = false): SnapshotOutcome
    {
        $account = $this->ledger->resolveAccount($account);
        $connection = $this->ledger->connection();

        // Inside a caller's transaction a plain MySQL read sees the snapshot
        // of the caller's first read, which predates the locks below: it
        // missed snapshots and postings committed while they were awaited,
        // and so wrote a duplicate boundary or a boundary over postings it
        // never summed. Locking reads see what is committed.
        $lockingRead = $connection->getDriverName() === 'mysql' && $connection->transactionLevel() > 0;

        return $connection->transaction(function () use ($account, $connection, $ignoreMinTail, $lockingRead) {
            // Serializes concurrent builds of one account (and guarded
            // transfers from it) without blocking readers. FOR UPDATE, unlike
            // transferGuarded's FOR NO KEY UPDATE on PostgreSQL, also waits for
            // every open transaction that already inserted a posting into the
            // account (each holds a KEY SHARE lock on the row until it ends),
            // so such a posting is committed before the boundary is chosen.
            $connection->table('ledger_accounts')->where('id', $account->id)->lockForUpdate()->value('id');

            // MySQL needs a second lock for that wait. A posting insert's
            // foreign key check share locks the account's entry in the unique
            // (id, currency) index it references, not the primary key row
            // locked above, so FOR UPDATE on the primary key alone never waits
            // for it. Locking through that index entry does. It is taken
            // after the primary key lock, so guarded transfers still queue on
            // the primary key first and cannot deadlock against it.
            if ($connection->getDriverName() === 'mysql') {
                $connection->select(
                    'SELECT id FROM ledger_accounts FORCE INDEX (ledger_accounts_id_currency_unique) WHERE id = ? AND currency = ? FOR UPDATE',
                    [$account->id, $account->currency],
                    false
                );
            }

            $previous = BalanceSnapshot::query()
                ->where('account_id', $account->id)
                ->orderByDesc('last_posting_id')
                ->when($lockingRead, fn ($query) => $query->sharedLock())
                ->first();

            $previousBoundary = $previous === null ? 0 : $previous->last_posting_id;
            $window = max(0, (int) config('ledgerkit.snapshot.safety_window_seconds', 300));

            $boundary = $connection->table('ledger_postings')
                ->where('account_id', $account->id)
                ->where('id', '>', $previousBoundary)
                ->where('created_at', '<=', Carbon::now()->subSeconds($window))
                ->when($lockingRead, fn ($query) => $query->sharedLock())
                ->max('id');

            if ($boundary === null) {
                return SnapshotOutcome::skipped(
                    $account,
                    0,
                    "no postings older than {$window}s past boundary {$previousBoundary}"
                );
            }

            $tail = $connection->table('ledger_postings')
                ->where('account_id', $account->id)
                ->where('id', '>', $previousBoundary)
                ->where('id', '<=', $boundary)
                ->when($lockingRead, fn ($query) => $query->sharedLock())
                ->selectRaw('COUNT(*) AS posting_count, COALESCE(SUM(amount), 0) AS total')
                ->first();

            $tailCount = (int) $tail->posting_count;
            $minTail = (int) config('ledgerkit.snapshot.min_tail', 1000);

            if (! $ignoreMinTail && $tailCount < $minTail) {
                return SnapshotOutcome::skipped($account, $tailCount, "tail {$tailCount} < min_tail {$minTail}");
            }

            $what = "snapshot balance of {$account->code}";
            $tailSum = ExactInteger::fromSum($tail->total, $what);

            $snapshot = BalanceSnapshot::query()->create([
                'account_id' => $account->id,
                'last_posting_id' => (int) $boundary,
                'balance' => $previous === null ? $tailSum : ExactInteger::add($previous->balance, $tailSum, $what),
                'posting_count' => ($previous === null ? 0 : $previous->posting_count) + $tailCount,
            ]);

            Log::info('ledger.snapshot_built', [
                'account_id' => $account->id,
                'boundary' => $snapshot->last_posting_id,
                'balance' => $snapshot->balance,
                'posting_count' => $snapshot->posting_count,
            ]);

            return SnapshotOutcome::built($account, $snapshot, $tailCount);
        });
    }
}
