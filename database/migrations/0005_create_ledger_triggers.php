<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use LedgerKit\Exceptions\UnsupportedDriverException;

/**
 * Engine-level enforcement of the ledger invariants, so that a writer which
 * bypasses LedgerService (raw SQL, a console session, another service) still
 * cannot corrupt the books.
 *
 * PostgreSQL gets all of it: immutable entries and postings, and the
 * balanced-at-commit check as deferred constraint triggers. MySQL is left
 * untouched here; it cannot express a commit-time check at all, and its
 * immutability triggers ship separately (see docs/architecture.md).
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('ledgerkit.connection');
    }

    public function up(): void
    {
        $connection = $this->connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        // Every check below looks postings up by entry_id. PostgreSQL does not
        // index foreign key columns on its own (MySQL does), and without this
        // the commit-time check is a sequential scan per inserted posting.
        $connection->statement(
            'CREATE INDEX ledger_postings_entry_id_index ON ledger_postings (entry_id)'
        );

        // OR REPLACE: migrate:fresh drops the tables (and with them the
        // triggers) but leaves functions behind, so a plain CREATE would fail
        // on the next fresh migration.
        $connection->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION ledger_reject_mutation() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'ledgerkit: % on % is not allowed; ledger rows are immutable, post a reversing entry instead',
                    TG_OP, TG_TABLE_NAME
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;

            CREATE TRIGGER ledger_entries_immutable
                BEFORE UPDATE OR DELETE ON ledger_entries
                FOR EACH ROW EXECUTE FUNCTION ledger_reject_mutation();

            CREATE TRIGGER ledger_postings_immutable
                BEFORE UPDATE OR DELETE ON ledger_postings
                FOR EACH ROW EXECUTE FUNCTION ledger_reject_mutation();

            CREATE OR REPLACE FUNCTION ledger_assert_entry_balanced(target_entry_id char(26)) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                line_count bigint;
                offending record;
            BEGIN
                SELECT COUNT(*) INTO line_count
                FROM ledger_postings
                WHERE entry_id = target_entry_id;

                IF line_count < 2 THEN
                    RAISE EXCEPTION 'ledgerkit: entry % has % posting(s); an entry needs at least 2',
                        target_entry_id, line_count
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT currency, SUM(amount) AS total INTO offending
                FROM ledger_postings
                WHERE entry_id = target_entry_id
                GROUP BY currency
                HAVING SUM(amount) <> 0
                ORDER BY currency
                LIMIT 1;

                IF FOUND THEN
                    RAISE EXCEPTION 'ledgerkit: entry % does not balance in %: postings sum to % instead of 0',
                        target_entry_id, offending.currency, offending.total
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION ledger_check_entry_balanced() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_TABLE_NAME = 'ledger_entries' THEN
                    PERFORM ledger_assert_entry_balanced(NEW.id);
                ELSE
                    PERFORM ledger_assert_entry_balanced(NEW.entry_id);
                END IF;

                RETURN NULL;
            END;
            $$;

            -- Deferred to commit: an entry's postings necessarily arrive one row
            -- (or one statement) at a time, so balance is only checkable once the
            -- whole entry is in. The entries trigger catches an entry committed
            -- with no postings at all, which the postings trigger never sees.
            CREATE CONSTRAINT TRIGGER ledger_postings_balanced
                AFTER INSERT ON ledger_postings
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION ledger_check_entry_balanced();

            CREATE CONSTRAINT TRIGGER ledger_entries_balanced
                AFTER INSERT ON ledger_entries
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION ledger_check_entry_balanced();
            SQL);
    }

    public function down(): void
    {
        $connection = $this->connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $connection->unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS ledger_entries_balanced ON ledger_entries;
            DROP TRIGGER IF EXISTS ledger_postings_balanced ON ledger_postings;
            DROP TRIGGER IF EXISTS ledger_postings_immutable ON ledger_postings;
            DROP TRIGGER IF EXISTS ledger_entries_immutable ON ledger_entries;
            DROP FUNCTION IF EXISTS ledger_check_entry_balanced();
            DROP FUNCTION IF EXISTS ledger_assert_entry_balanced(char(26));
            DROP FUNCTION IF EXISTS ledger_reject_mutation();
            DROP INDEX IF EXISTS ledger_postings_entry_id_index;
            SQL);
    }

    /**
     * @throws UnsupportedDriverException
     */
    private function connection(): ConnectionInterface
    {
        $connection = DB::connection($this->getConnection());
        $driver = $connection->getDriverName();

        if (! in_array($driver, UnsupportedDriverException::SUPPORTED_DRIVERS, true)) {
            throw UnsupportedDriverException::forDriver($driver);
        }

        return $connection;
    }
};
