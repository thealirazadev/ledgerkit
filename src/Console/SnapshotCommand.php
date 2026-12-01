<?php

namespace LedgerKit\Console;

use Illuminate\Console\Command;
use LedgerKit\Exceptions\UnknownAccountException;
use LedgerKit\LedgerService;
use LedgerKit\Models\Account;
use LedgerKit\SnapshotBuilder;
use LedgerKit\SnapshotOutcome;

class SnapshotCommand extends Command
{
    private const USAGE_ERROR = 2;

    private const CHUNK = 500;

    protected $signature = 'ledger:snapshot
        {--account= : Build for one account code only}
        {--force : Ignore snapshot.min_tail}';

    protected $description = 'Append balance snapshots for accounts with enough settled postings';

    public function handle(LedgerService $ledger, SnapshotBuilder $builder): int
    {
        $connection = $ledger->connection();

        $this->line("connection: {$connection->getName()} ({$connection->getDatabaseName()})");

        $code = $this->option('account');
        $force = (bool) $this->option('force');

        if ($code !== null) {
            try {
                $account = $ledger->account((string) $code);
            } catch (UnknownAccountException $e) {
                $this->getOutput()->getErrorStyle()->writeln("error [{$e->errorCode()}]: {$e->getMessage()}");

                return self::USAGE_ERROR;
            }

            $written = $this->report($builder->attempt($account, $force), strlen($account->code)) ? 1 : 0;
            $this->line("snapshots written: {$written}");

            return self::SUCCESS;
        }

        $width = (int) Account::query()->max($connection->raw('LENGTH(code)'));

        if ($width === 0) {
            $this->line('no ledger accounts; nothing to snapshot');
            $this->line('snapshots written: 0');

            return self::SUCCESS;
        }

        $written = 0;

        // One transaction (and one account row lock) per account, never one
        // across the whole run.
        foreach (Account::query()->lazyById(self::CHUNK) as $account) {
            $written += $this->report($builder->attempt($account, $force), $width) ? 1 : 0;
        }

        $this->line("snapshots written: {$written}");

        return self::SUCCESS;
    }

    private function report(SnapshotOutcome $outcome, int $width): bool
    {
        $code = str_pad($outcome->account->code, $width);

        if ($outcome->snapshot === null) {
            $this->line("{$code}  skipped ({$outcome->skipReason})");

            return false;
        }

        $this->line(sprintf(
            '%s  boundary %d  balance %d  (tail was %d postings)',
            $code,
            $outcome->snapshot->last_posting_id,
            $outcome->snapshot->balance,
            $outcome->tail,
        ));

        return true;
    }
}
