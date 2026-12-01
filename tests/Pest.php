<?php

use Illuminate\Support\Facades\DB;
use LedgerKit\Tests\TestCase;

uses(TestCase::class)->in('Feature');

/**
 * Runs $callback in one transaction with the ledger's own triggers switched
 * off on PostgreSQL, so a test can plant rows the engine would otherwise
 * refuse (an unbalanced entry for ledger:verify to find, for example).
 * Disabling is transactional, so nothing outlives the callback. Constraints
 * that are not triggers (CHECK, foreign keys, unique) still apply. MySQL has
 * no ledger triggers to switch off, so there it is a plain transaction.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function withoutLedgerTriggers(Closure $callback): mixed
{
    $connection = DB::connection(config('ledgerkit.connection'));

    return $connection->transaction(function () use ($connection, $callback) {
        $pgsql = $connection->getDriverName() === 'pgsql';

        if ($pgsql) {
            $connection->statement('ALTER TABLE ledger_entries DISABLE TRIGGER USER');
            $connection->statement('ALTER TABLE ledger_postings DISABLE TRIGGER USER');
        }

        $result = $callback();

        if ($pgsql) {
            $connection->statement('ALTER TABLE ledger_entries ENABLE TRIGGER USER');
            $connection->statement('ALTER TABLE ledger_postings ENABLE TRIGGER USER');
        }

        return $result;
    });
}
