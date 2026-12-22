<?php

namespace LedgerKit\Console;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Log;
use LedgerKit\Exceptions\UnknownAccountException;
use LedgerKit\LedgerService;

class VerifyCommand extends Command
{
    private const USAGE_ERROR = 2;

    protected $signature = 'ledger:verify {--account= : Limit the snapshot pass to one account code}';

    protected $description = 'Re-prove ledger invariants from the stored postings';

    public function handle(LedgerService $ledger): int
    {
        $connection = $ledger->connection();

        $this->line("connection: {$connection->getName()} ({$connection->getDatabaseName()})");

        $accountId = null;
        $code = $this->option('account');

        if ($code !== null) {
            // Through the ledger, not a raw lookup: MySQL's default collation
            // ignores case and trailing spaces, so a raw lookup would accept
            // 'CASH.MAIN ' there and refuse it on PostgreSQL.
            try {
                $accountId = $ledger->account((string) $code)->id;
            } catch (UnknownAccountException $e) {
                $this->getOutput()->getErrorStyle()->writeln("error [{$e->errorCode()}]: {$e->getMessage()}");

                return self::USAGE_ERROR;
            }
        }

        $entryViolations = $this->entryViolations($connection);
        $entriesChecked = $connection->table('ledger_entries')->count();
        $this->line(sprintf(
            'entries checked:   %6d .. %s (zero-sum, 2+ postings, posted_at agreement)',
            $entriesChecked,
            $entryViolations === [] ? 'ok' : 'FAIL'
        ));

        [$snapshotsChecked, $snapshotViolations] = $this->snapshotViolations($connection, $accountId);
        $this->line(sprintf(
            'snapshots checked: %6d .. %s (balance and count match full recomputation)',
            $snapshotsChecked,
            $snapshotViolations === [] ? 'ok' : 'FAIL'
        ));

        $violations = [...$entryViolations, ...$snapshotViolations];

        if ($violations === []) {
            Log::info('ledger.verify_passed', [
                'entries_checked' => $entriesChecked,
                'snapshots_checked' => $snapshotsChecked,
            ]);
            $this->line('verify: clean');

            return self::SUCCESS;
        }

        foreach ($violations as $violation) {
            $this->line($violation);
        }

        Log::error('ledger.verify_failed', ['violations' => $violations]);
        $this->line(sprintf('verify: %d violation(s)', count($violations)));

        return self::FAILURE;
    }

    /**
     * @return list<string>
     */
    private function entryViolations(ConnectionInterface $connection): array
    {
        $violations = [];

        $short = $connection->table('ledger_entries as e')
            ->leftJoin('ledger_postings as p', 'p.entry_id', '=', 'e.id')
            ->groupBy('e.id')
            ->havingRaw('COUNT(p.id) < 2')
            ->orderBy('e.id')
            ->selectRaw('e.id AS entry_id, COUNT(p.id) AS posting_count')
            ->get();

        foreach ($short as $row) {
            $violations[] = "FAIL entry {$row->entry_id} has {$row->posting_count} posting(s) (expected at least 2)";
        }

        $unbalanced = $connection->table('ledger_postings')
            ->groupBy('entry_id', 'currency')
            ->havingRaw('SUM(amount) <> 0')
            ->orderBy('entry_id')
            ->orderBy('currency')
            ->selectRaw('entry_id, currency, SUM(amount) AS total')
            ->get();

        foreach ($unbalanced as $row) {
            $violations[] = "FAIL entry {$row->entry_id} currency {$row->currency} sum {$row->total} (expected 0)";
        }

        $drifted = $connection->table('ledger_postings as p')
            ->join('ledger_entries as e', 'e.id', '=', 'p.entry_id')
            ->whereColumn('p.posted_at', '<>', 'e.posted_at')
            ->orderBy('p.id')
            ->get(['p.id as posting_id', 'p.entry_id']);

        foreach ($drifted as $row) {
            $violations[] = "FAIL posting {$row->posting_id} posted_at differs from entry {$row->entry_id}";
        }

        return $violations;
    }

    /**
     * Checks the latest snapshot of each account, the one balance reads start
     * from, against a full recomputation up to its boundary.
     *
     * One set-based query for every snapshot instead of one query per snapshot,
     * and the comparison happens in SQL: SUM over bigint is exact there, so no
     * value has to survive a round trip through PHP integers to be compared.
     * Only the drifted snapshots come back, so memory follows the number of
     * violations, not the number of accounts.
     *
     * @return array{0: int, 1: list<string>}
     */
    private function snapshotViolations(ConnectionInterface $connection, int|string|null $accountId): array
    {
        $latest = $connection->table('ledger_balance_snapshots')
            ->when($accountId !== null, fn ($query) => $query->where('account_id', $accountId))
            ->groupBy('account_id')
            ->selectRaw('account_id, MAX(last_posting_id) AS boundary');

        $checked = $connection->query()->fromSub($latest, 'latest')->count();

        $drifted = $connection->table('ledger_balance_snapshots as s')
            ->joinSub($latest, 'latest', function (JoinClause $join) {
                $join->on('latest.account_id', '=', 's.account_id')
                    ->on('latest.boundary', '=', 's.last_posting_id');
            })
            ->join('ledger_accounts as a', 'a.id', '=', 's.account_id')
            ->leftJoin('ledger_postings as p', function (JoinClause $join) {
                $join->on('p.account_id', '=', 's.account_id')
                    ->on('p.id', '<=', 's.last_posting_id');
            })
            ->groupBy('s.id', 's.balance', 's.posting_count', 'a.code')
            ->havingRaw('s.balance <> COALESCE(SUM(p.amount), 0) OR s.posting_count <> COUNT(p.id)')
            ->orderBy('s.id')
            ->selectRaw(
                's.id, s.balance, s.posting_count, a.code, '
                .'COALESCE(SUM(p.amount), 0) AS recomputed_balance, COUNT(p.id) AS recomputed_count, '
                .'CASE WHEN s.balance <> COALESCE(SUM(p.amount), 0) THEN 1 ELSE 0 END AS balance_drifted'
            )
            ->get();

        $violations = [];

        foreach ($drifted as $snapshot) {
            if ((int) $snapshot->balance_drifted === 1) {
                $violations[] = "FAIL snapshot {$snapshot->id} account {$snapshot->code} stored {$snapshot->balance} recomputed {$snapshot->recomputed_balance}";
            }

            if ((int) $snapshot->posting_count !== (int) $snapshot->recomputed_count) {
                $violations[] = "FAIL snapshot {$snapshot->id} account {$snapshot->code} stored count {$snapshot->posting_count} recomputed {$snapshot->recomputed_count}";
            }
        }

        return [$checked, $violations];
    }
}
