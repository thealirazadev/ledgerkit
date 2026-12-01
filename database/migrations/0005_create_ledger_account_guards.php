<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use LedgerKit\Exceptions\UnsupportedDriverException;

/**
 * Engine-level backing for rules the PHP side already applies, so a writer
 * that skips the Account model (a query builder update, saveQuietly(), raw
 * SQL) cannot break them:
 *
 * - an account's code, type and currency are write once;
 * - an account code matches the documented format;
 * - an entry cannot name itself as the entry it reverses.
 *
 * PostgreSQL only for now, like the other ledger triggers; on MySQL this
 * migration is a no-op and the model guard remains the only line.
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

        // OR REPLACE: migrate:fresh drops tables, and their triggers, but
        // leaves functions behind.
        $connection->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION ledgerkit_account_write_once() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.code IS DISTINCT FROM OLD.code
                    OR NEW.type IS DISTINCT FROM OLD.type
                    OR NEW.currency IS DISTINCT FROM OLD.currency THEN
                    RAISE EXCEPTION 'ledgerkit: account % is write once except for its name', OLD.code
                        USING ERRCODE = 'restrict_violation';
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER ledger_accounts_write_once
                BEFORE UPDATE ON ledger_accounts
                FOR EACH ROW EXECUTE FUNCTION ledgerkit_account_write_once();

            -- Same rule as LedgerService. In a PostgreSQL regex `$` matches only
            -- at the very end, so a trailing newline is refused here too.
            ALTER TABLE ledger_accounts ADD CONSTRAINT ledger_accounts_code_check
                CHECK (code ~ '^[a-z0-9._-]{1,64}$');

            -- The self-referencing foreign key is satisfied by the row itself,
            -- and the unique index would then let the entry use up its own one
            -- reversal, so a real reversal could never be posted.
            ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_not_self_reversing_check
                CHECK (reverses_entry_id <> id);
            SQL);
    }

    public function down(): void
    {
        $connection = $this->connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $connection->unprepared(<<<'SQL'
            ALTER TABLE ledger_entries DROP CONSTRAINT IF EXISTS ledger_entries_not_self_reversing_check;
            ALTER TABLE ledger_accounts DROP CONSTRAINT IF EXISTS ledger_accounts_code_check;
            DROP TRIGGER IF EXISTS ledger_accounts_write_once ON ledger_accounts;
            DROP FUNCTION IF EXISTS ledgerkit_account_write_once();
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
