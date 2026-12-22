# Design decisions

This file records the engineering decisions behind ledgerkit that the code in this repository
already reflects, with the reason for each and the bugs or edge cases that shaped them. The
remaining parts of the design (the MySQL immutability triggers and `ledger:demo`) are specified in `docs/architecture.md` and `docs/api-contracts.md`.

## 1. Amounts are signed integers, debit positive

`ledger_postings.amount` is a signed `bigint` in minor units. A debit is stored positive and a
credit negative, instead of an unsigned amount plus a side column. With this convention
"balanced" is exactly `SUM(amount) = 0` per currency, which one query can check, and there is no
class of bug where the amount and the side disagree. Callers never touch raw signs:
`EntryDraft::debit()` and `credit()` apply a `+1` or `-1` sign to the line, so a reversal is a
plain negation of every line.

## 2. Posting currency is enforced by a composite foreign key

`ledger_accounts` carries a unique `(id, currency)` index whose only purpose is to be the target
of the foreign key `(account_id, currency)` on `ledger_postings`. That makes "a posting's
currency equals its account's currency" a database guarantee on both PostgreSQL and MySQL
without a trigger, at no read-time cost. The redundant `currency` column on postings is the
price, and it is also the column balance queries want to read. `EntryDraft` takes each posting's
currency from the resolved account, so the library path can never produce a mismatch, and
`SchemaConstraintTest` proves a raw insert in the wrong currency is rejected.

## 3. Entry ids are ULIDs, posting ids are an integer sequence

`ledger_entries.id` is a 26-character ULID generated in `EntryDraft::compile()`. Entries are what
a host application exposes and stores, and ULIDs are safe to expose and still sortable.
`ledger_postings.id` is a `bigint` identity instead, because the snapshot table needs a monotone,
comparable boundary key: `ledger_balance_snapshots.last_posting_id` is an inclusive boundary, and
"snapshot plus postings with a higher id equals full recomputation" only works with an ordered
integer key. Snapshots are append-only; the unique `(account_id, last_posting_id)` index makes a
rebuild at the same boundary a no-op, and `posting_count` lets a verifier cross-check a snapshot
cheaply.

## 4. Constraints live in the database, not only in PHP

Every rule PHP validates also has a database backstop, so a writer that bypasses the library
cannot corrupt the books: a CHECK that `amount <> 0`, a CHECK on account `type` membership, a
CHECK on the currency format, unique `code`, unique `idempotency_key`, and unique
`reverses_entry_id`. `tests/Feature/SchemaConstraintTest.php` deliberately inserts raw rows to
prove each backstop fires.

Edge case found on MySQL: string comparison there is case insensitive by default, so
`REGEXP '^[A-Z]{3}$'` alone also accepts `usd`. The MySQL CHECK therefore adds
`CAST(currency AS BINARY) = CAST(UPPER(currency) AS BINARY)`. PostgreSQL keeps the plain
`~ '^[A-Z]{3}$'`.

The same collation made idempotency keys collide on MySQL: the unique index and the replay
lookup treated `abc`, `ABC` and `abc ` as one key, so a post could replay, or conflict with,
another caller's entry. `0006_make_ledger_idempotency_key_binary.php` turns the column into
`VARBINARY(764)` on MySQL (191 characters of up to 4 bytes). `utf8mb4_bin` was not enough: it is
case sensitive but still ignores trailing spaces. PostgreSQL already compares text exactly, so
the migration is a no-op there.

## 5. Unique indexes decide races, not reads

Where two concurrent callers could both pass a "does it exist yet" check, the unique index is
the arbiter. `LedgerService::createAccount()` inserts directly and translates a unique violation
(SQLSTATE `23505` on PostgreSQL, error `1062` on MySQL) into `InvalidAccountException`; any other
`QueryException` is re-thrown untouched. The same reasoning puts unique indexes on
`idempotency_key` (at most one entry per key) and `reverses_entry_id` (at most one reversal per
entry), so neither guarantee depends on a read racing a write.

## 6. Only PostgreSQL and MySQL are supported

Every migration calls a driver guard first and throws `UnsupportedDriverException`
(`unsupported_driver`) for anything other than `pgsql` or `mysql`, before any DDL runs, so
nothing half-applies. SQLite in particular is refused because the correctness story relies on
triggers and row locks it cannot express, and quietly running there would ship a weaker ledger.
Driver-specific SQL (the currency CHECK) sits inside the migrations behind an explicit `match`
on the driver name.

## 7. Primary key declared before the self-referencing foreign key

`ledger_entries.reverses_entry_id` references `ledger_entries.id`. Declaring the primary key with
the `->primary()` column modifier failed on PostgreSQL with "no unique constraint matching given
keys", because the schema builder compiles that modifier after the foreign key commands. The
migration calls `$table->primary('id')` explicitly right after the column, which orders the
primary key first on both engines.

## 8. Money input is integers or exact decimal strings, never floats

An amount is either `int` minor units or a decimal string such as `'12.50'`. A float is accepted
by the method signature only so it can be rejected with `invalid_amount` and a clear message
instead of a `TypeError`. Decimal strings are converted once, with bcmath, against the currency's
ISO 4217 minor-unit exponent (a short table of non-2 exponents, defaulting to 2). Sub-minor
precision is refused rather than rounded, since it is a caller bug. Edge cases handled along the
way:

- The magnitude is bounded by `PHP_INT_MAX` rather than `PHP_INT_MIN`, so negating a line for
  the credit side or for a reversal can never overflow.
- Per-currency sums use `bcadd` instead of `+=`, because adding two large int64 amounts can
  leave PHP's integer range and silently become a float.
- Zero amounts are rejected, matching the database CHECK.

## 9. The entry draft is immutable and validates before any SQL

`EntryDraft` is a readonly builder: every mutator returns a new draft, so a half-built draft can
be shared or reused safely. `compile()` performs all PHP-side checks (at least two lines,
amounts, account resolution, per-currency zero sums, metadata lengths) and returns the exact rows
to insert, with no write SQL run, so a rejected draft persists nothing. Account codes are
resolved in a single `whereIn` query, and an `Account` model passed in directly is only trusted
if it is a persisted model (`exists`), so an unsaved instance cannot slip through. The entry's `posted_at` is copied onto every posting row so
as-of queries can read postings alone.

## 10. One exception hierarchy with stable codes and safe context

Every library error extends `LedgerException`, which exposes a stable `errorCode()` and a
`context()` array. Context carries ids, codes and reasons only, never full posting lines, so
exception payloads are safe to log in a host application. A draft with fewer than two lines and
one whose sums do not reach zero both report `unbalanced_entry`; metadata that is empty or wider
than its column reports `invalid_entry`.

## 11. Tests run against real engines

There is no SQLite stand-in in the test suite. `tests/TestCase.php` boots orchestra/testbench on
PostgreSQL or MySQL (chosen by `LEDGERKIT_TEST_DB`) and runs `migrate:fresh` per test, because the
behaviour under test lives in CHECK constraints, foreign keys and unique indexes that an
in-memory database would not reproduce. A dedicated `sqlite_unsupported` connection exists only
so the driver guard has something to refuse.

## 12. Laravel 12 components, no advisory ignores

The package first pinned `illuminate/*` 11.x and carried three `config.policy.advisories.ignore-id`
entries, because `orchestra/testbench` 9 pulls in `laravel/framework` 11.x as a dev dependency and
composer blocks that branch for advisories fixed only in 12.x. Laravel 11 no longer gets security
fixes, so the ignores only grew. The runtime requirements now pin `illuminate/*` 12.x and the test
harness uses `orchestra/testbench` 10; `composer audit` is clean with no ignores. Supporting a newer
major is the same move again: bump the three components and testbench together.

## 13. ledger:verify recomputes snapshots in one set-based query

The snapshot pass used to run one aggregate query per account's latest snapshot and compare the
two sums in PHP with `bccomp`. On a ledger with many accounts that is one round trip per account,
and every snapshot row came back to PHP whether it was fine or not. It now joins each latest
snapshot to the account's postings up to its boundary, groups once, and lets `HAVING` keep only
the snapshots whose stored balance or count differs from the recomputation. The query count no
longer grows with the number of accounts (`VerifyCommandTest` pins it), memory follows the number
of violations, and the comparison happens where `SUM` over `bigint` is exact, so a recomputed
balance beyond the 64-bit range is still compared and printed digit for digit. It is still a
full recomputation from postings, deliberately sharing no code with the balance reads or the
snapshot builder it checks.

## 14. Posting writes two statements and lets the key's unique index settle retries

`post()` compiles the draft first, so a rejected draft runs no write SQL, then inserts the entry
row and all postings (one multi-row insert) in a single transaction and nothing else, which keeps
the snapshot safety window an easy assumption. With an idempotency key there is no read before
the insert: two concurrent retries both insert, the unique index on `idempotency_key` picks the
winner, and the loser catches the unique violation, rolls back and reads the winner. Matching
fingerprints return the stored entry with `replayed = true`; different ones raise
`idempotency_conflict` and log both fingerprints, never the lines.

The fingerprint is a sha256 over the sorted `account_id:currency:amount` lines, so line order,
description, actor, external ref and `posted_at` do not count: a webhook retried a minute later
with a fresh timestamp is still the same payment. Inside a caller's transaction Laravel runs the
write in a savepoint, so a replay rolls back only the failed insert and the caller's transaction
stays usable on PostgreSQL, where any error would otherwise abort the whole transaction. On MySQL
the re-reads after a unique violation are locking reads: under its default repeatable read, a
plain read inside a caller's transaction that has already read sees that earlier snapshot, so it missed
an entry another connection committed since, and surfaced the raw duplicate-key error instead of
the replay.

## 15. Transfers, guarded transfers and reversals are drafts like any other

`transfer()` builds `credit $from / debit $to` and posts it through the same path as any entry,
so validation, idempotency and the database invariants are shared, not re-implemented. Both
accounts are resolved and their currencies compared first (`currency_mismatch`). A negative
amount is refused: on a plain draft a negative debit is how a reversal negates a line, but in a
transfer it would quietly move money from `$to` to `$from`, and a guard checking `$from`'s
balance would approve a move it never looked at.

`transferGuarded()` resolves and validates everything before it opens its transaction, then
locks the source account row (the snapshot builder's lock on that row conflicts with it), reads
the balance under it, calls the guard, and posts. On PostgreSQL the lock is `FOR NO KEY UPDATE`, not
`FOR UPDATE`: every posting insert takes a `KEY SHARE` lock on its account through the foreign
key, and `FOR UPDATE` blocks it, so a guarded transfer from A to B and one from B to A at the
same moment deadlocked and one of them failed. `FOR NO KEY UPDATE` still serializes guarded
transfers of one account, and against snapshot builds. MySQL has no such mode and keeps
`FOR UPDATE`, but does not need one: the postings foreign key references the unique
`(id, currency)` index, so its shared lock lands on that index entry, not on the primary key row
`FOR UPDATE` holds, and opposite guarded transfers both proceed there too. A test runs the two
transfers from two processes at once on both engines.

Locking both accounts in ascending id order was considered as the MySQL fix and not adopted:
on MySQL 8.0 the deadlock did not reproduce with the current lock (the two-process test passes
there, and fails with a deadlock on PostgreSQL under plain `FOR UPDATE`, so it does catch one),
and taking the destination lock as well would make a guarded transfer into an account wait for
that account's own guarded transfer, which the current design lets through. A retry whose
idempotency key is
already stored skips the guard and replays: the first call already spent the balance, so asking
the guard again would refuse a transfer that has in fact happened.

On MySQL, inside a caller's transaction, the balance the guard receives comes from a locking
read of the posting tail. Under MySQL's default repeatable read, a plain read there sees the
snapshot fixed by the caller's first read, which can predate the row lock: a transfer another
connection committed while this one waited was invisible, and the guard approved a debit the
account could no longer cover. Outside a caller's transaction the first plain read already
comes after the lock, so it stays lock free there, which keeps the opposite-transfers test free
of deadlocks. Inside one, the shared locks on the account's postings last until the caller
commits: postings into that account wait for it, and two opposite guarded transfers in two
callers' transactions at the same moment can deadlock, which MySQL resolves by rolling one of
them back with error 1213 for the caller to retry. A refused or retried transfer is the price of
never approving one against a stale balance. PostgreSQL's default read committed takes a fresh snapshot per statement and
needs neither. The snapshot builder reads the same way in a caller's MySQL transaction: with the
old snapshot it missed a boundary another connection had just written and failed on the unique
`(account_id, last_posting_id)` index, or chose a boundary over postings committed while it
waited for their writers and never summed them.

`reverse()` refuses an entry that already has a reversal before building anything, and a
racing caller that passes that read still loses on the unique `reverses_entry_id` index, where
`post()` re-reads which unique index refused the insert and raises `already_reversed`. The
reversal is a draft whose lines debit each original account by the negated amount, so it is
balanced by construction, and reversing a reversal restores the original effect.
