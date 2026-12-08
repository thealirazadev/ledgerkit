# ledgerkit

A double-entry money ledger library for Laravel, planned as a composer package. Applications
that track money internally usually start with a `balance` column and a log table, and pay for
it later: drifting balances, double-posts on retried calls, races between concurrent writes,
and no way to prove what a balance was on a past date. ledgerkit is planned to replace that with
a real ledger: typed accounts, journal entries whose postings must balance to zero per currency,
immutable postings with corrections as reversing entries, idempotency keys on entry creation,
and exact integer balance queries - with the invariants pushed into the database itself wherever
the engine can enforce them, so even code that bypasses the library cannot corrupt the books.

## The problem it solves

Money state kept as mutable balance columns cannot answer "why is this number what it is", and
it breaks quietly: a retried webhook posts twice, two concurrent transfers interleave, a bug
UPDATEs history. A double-entry ledger makes every change an append-only, balanced, attributable
record, and makes every balance a provable sum. ledgerkit is that ledger as a library, so a
Laravel application gets bank-grade bookkeeping semantics without building them from scratch.

## Planned features

- Accounts with a unique code, one of five types (asset, liability, income, expense, equity),
  and a fixed ISO 4217 currency.
- Journal entries of two or more postings that must sum to zero per currency, stored as signed
  integer minor units; no floats anywhere, bcmath for any derived arithmetic.
- Immutable entries and postings: UPDATE and DELETE rejected by database triggers on both
  supported engines; corrections are reversing entries, at most one reversal per entry.
- Database-enforced balancing on PostgreSQL via a deferrable constraint trigger checked at
  commit; a documented, narrower guarantee on MySQL.
- Idempotency keys on entry creation, correct under the concurrent-retry race: a retry returns
  the original entry, a changed payload under the same key raises a conflict.
- Current and as-of-date balance queries computed from postings, with an optional append-only
  snapshot table for fast current-balance reads and a verify command that proves snapshot plus
  tail equals full recomputation.
- A transfer helper for the common two-account case, plus a guarded variant that locks the
  source account row for overdraft-style checks.
- Audit metadata on every entry: description, external ref, actor, and a business `posted_at`
  distinct from insertion time.
- Artisan commands: `ledger:demo` (scripted end-to-end scenario), `ledger:verify` (read-only
  invariant proof), `ledger:snapshot` (balance snapshot builder).

## Usage (implemented today)

The service provider and the `Ledger` facade alias are auto-discovered, and the provider loads
the package migrations, so `php artisan migrate` creates the schema. Then:

```php
use LedgerKit\AccountType;
use LedgerKit\Facades\Ledger;

// Code: lowercase letters, digits, '.', '_' or '-' (1 to 64 chars). Currency: ISO 4217, e.g. 'USD'.
$cash = Ledger::createAccount('assets.cash', 'Cash on hand', AccountType::Asset, 'USD');

$same = Ledger::account('assets.cash'); // throws UnknownAccountException if the code is missing
```

```php
$result = Ledger::entry()
    ->debit('assets.cash', 10_000)           // +100.00 USD, minor units or '100.00'
    ->credit('income.subscriptions', 10_000)
    ->describe('invoice 4411 paid')
    ->externalRef('invoice:4411')
    ->withIdempotencyKey('invoice-4411-payment')
    ->post();

$result->entry;     // the stored Entry (ULID id)
$result->postings;  // its Postings
$result->replayed;  // true when a retry with the same key and lines returned the first entry
```

```php
Ledger::transfer('wallet.user42', 'wallet.user77', 2_500, idempotencyKey: 'tip-9081');

// Locks the source account row, hands the guard its balance, posts only if the guard returns.
Ledger::transferGuarded('wallet.user42', 'fees.platform', 500, guard: function (int $balance) {
    if ($balance < 500) {
        throw new InsufficientFunds;   // your own exception; nothing is written
    }
});

Ledger::reverse($result->entry);   // negated copy of every posting; at most once per entry
```

```php
Ledger::balance('assets.cash');                                  // signed minor units, debit positive
Ledger::balanceAsOf('assets.cash', new DateTimeImmutable('2026-01-31 23:59:59'));
```

```bash
php artisan ledger:snapshot                      # append balance snapshots (--account=, --force)
php artisan ledger:verify                        # read-only invariant proof
php artisan ledger:verify --account=assets.cash  # limit the snapshot pass to one account
```

## Stack

- PHP 8.3, composer package (`illuminate/database`, `illuminate/support`,
  `illuminate/console` ^12), `ext-bcmath`
- PostgreSQL 15+ (primary) / MySQL 8.x (supported); SQLite intentionally unsupported
- Pest on PHPUnit with orchestra/testbench, run against both real engines
- Laravel Pint (default Laravel preset, no config file)

## Docs

| File | Contents |
|---|---|
| [docs/architecture.md](docs/architecture.md) | Stack rationale, data model, flows, failure modes, invariants |
| [docs/design.md](docs/design.md) | API ergonomics and CLI output design |
| [docs/testing.md](docs/testing.md) | Test strategy, commands, CI |
| [docs/api-contracts.md](docs/api-contracts.md) | Public PHP API, commands, error codes, config |
| [docs/decisions.md](docs/decisions.md) | Design decisions and the reasons behind them |

## Status

Work in progress. Implemented today: the package skeleton and service provider, the
constraint-hardened schema for PostgreSQL and MySQL (accounts, entries, postings, balance
snapshots), account creation and lookup (code, type and currency are write once), the
validating entry draft and `post()`, which writes an entry and its postings in one transaction
with idempotency keys (a retry with the same lines is replayed, changed lines are an
`idempotency_conflict`), `transfer()`, `transferGuarded()` and `reverse()`, current and as-of
balance queries, the snapshot builder and `ledger:snapshot`, the read-only `ledger:verify`
command, read-only `Entry` and `Posting` models, and on PostgreSQL the engine-level triggers:
entries and postings reject UPDATE and DELETE, and an entry that does not balance (or has fewer
than two postings) is aborted at commit whoever wrote it. The MySQL immutability triggers and
`ledger:demo` are specified in `docs/architecture.md` and `docs/api-contracts.md` and not built
yet; `ledger:demo` is not registered until it exists.
