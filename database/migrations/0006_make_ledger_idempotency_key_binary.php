<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Makes idempotency keys compare byte for byte on MySQL.
 *
 * The column was created with the connection's collation, which on MySQL is
 * case insensitive and ignores trailing spaces (utf8mb4_unicode_ci and the
 * other PAD SPACE collations). The unique index and the replay lookup then
 * treated "abc", "ABC" and "abc " as one key, so a post with one of them
 * replayed, or conflicted with, the entry of another. utf8mb4_bin is not
 * enough: it is case sensitive but still pads trailing spaces. VARBINARY
 * compares raw bytes on MySQL and MariaDB alike. 764 bytes holds the longest
 * key EntryDraft accepts (191 characters of up to 4 bytes each).
 *
 * PostgreSQL already compares text exactly; there this migration is a no-op.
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

        if ($connection->getDriverName() !== 'mysql') {
            return;
        }

        // MODIFY keeps the existing unique index; stored keys keep their bytes.
        $connection->statement('ALTER TABLE ledger_entries MODIFY idempotency_key VARBINARY(764) NULL');
    }

    public function down(): void
    {
        $connection = $this->connection();

        if ($connection->getDriverName() !== 'mysql') {
            return;
        }

        $charset = $connection->getConfig('charset') ?? 'utf8mb4';
        $collation = $connection->getConfig('collation') ?? 'utf8mb4_unicode_ci';

        foreach ([$charset, $collation] as $name) {
            if (preg_match('/^[A-Za-z0-9_]+$/D', $name) !== 1) {
                throw new InvalidArgumentException("Unexpected charset or collation name [{$name}].");
            }
        }

        // Fails on the unique index if keys that differ only in case or
        // trailing spaces were stored while the column was binary.
        $connection->statement(
            "ALTER TABLE ledger_entries MODIFY idempotency_key VARCHAR(191) CHARACTER SET {$charset} COLLATE {$collation} NULL"
        );
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->getConnection());
    }
};
