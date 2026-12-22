<?php

use Illuminate\Support\Facades\DB;
use LedgerKit\AccountType;
use LedgerKit\Exceptions\CurrencyMismatchException;
use LedgerKit\Exceptions\IdempotencyConflictException;
use LedgerKit\Exceptions\InvalidAmountException;
use LedgerKit\Exceptions\UnknownAccountException;
use LedgerKit\Facades\Ledger;
use LedgerKit\Models\Entry;
use LedgerKit\Models\Posting;

final class InsufficientFundsForTest extends RuntimeException {}

function walletAccounts(): void
{
    Ledger::createAccount('wallet.user42', 'Wallet 42', AccountType::Asset, 'USD');
    Ledger::createAccount('wallet.user77', 'Wallet 77', AccountType::Asset, 'USD');
    Ledger::createAccount('equity.funding', 'Funding', AccountType::Equity, 'USD');
    Ledger::createAccount('wallet.eur', 'Wallet EUR', AccountType::Asset, 'EUR');
}

function fund(string $wallet, int $amount): void
{
    Ledger::transfer('equity.funding', $wallet, $amount);
}

/** The overdraft check a caller would pass: refuse when the balance cannot cover $amount. */
function floorAt(int $amount): Closure
{
    return function (int $balance) use ($amount): void {
        if ($balance < $amount) {
            throw new InsufficientFundsForTest;
        }
    };
}

it('credits the source and debits the destination', function () {
    walletAccounts();
    fund('wallet.user42', 10_000);

    $result = Ledger::transfer('wallet.user42', 'wallet.user77', 2_500,
        description: 'tip', externalRef: 'tip:9081', actor: 'user:42');

    expect($result->replayed)->toBeFalse()
        ->and($result->postings->pluck('amount')->all())->toBe([-2_500, 2_500])
        ->and($result->entry->description)->toBe('tip')
        ->and($result->entry->external_ref)->toBe('tip:9081')
        ->and($result->entry->actor)->toBe('user:42')
        ->and(Ledger::balance('wallet.user42'))->toBe(7_500)
        ->and(Ledger::balance('wallet.user77'))->toBe(2_500);
});

it('accepts account models and decimal strings', function () {
    walletAccounts();

    Ledger::transfer(Ledger::account('wallet.user42'), Ledger::account('wallet.user77'), '12.50');

    expect(Ledger::balance('wallet.user77'))->toBe(1_250);
});

it('replays a transfer retried with the same key and refuses a changed one', function () {
    walletAccounts();

    $first = Ledger::transfer('wallet.user42', 'wallet.user77', 2_500, idempotencyKey: 'tip-9081');
    $retry = Ledger::transfer('wallet.user42', 'wallet.user77', 2_500, idempotencyKey: 'tip-9081');

    expect($retry->replayed)->toBeTrue()
        ->and($retry->entry->id)->toBe($first->entry->id)
        ->and(fn () => Ledger::transfer('wallet.user42', 'wallet.user77', 3_000, idempotencyKey: 'tip-9081'))
        ->toThrow(IdempotencyConflictException::class);

    expect(Entry::query()->count())->toBe(1);
});

it('refuses a transfer across currencies', function () {
    walletAccounts();

    try {
        Ledger::transfer('wallet.user42', 'wallet.eur', 100);
        $this->fail('Expected a currency mismatch.');
    } catch (CurrencyMismatchException $e) {
        expect($e->errorCode())->toBe('currency_mismatch')
            ->and($e->context())->toBe([
                'from' => 'wallet.user42',
                'from_currency' => 'USD',
                'to' => 'wallet.eur',
                'to_currency' => 'EUR',
            ]);
    }

    expect(Posting::query()->count())->toBe(0);
});

it('refuses negative and zero amounts', function (int|string $amount, string $reason) {
    walletAccounts();

    try {
        Ledger::transfer('wallet.user42', 'wallet.user77', $amount);
        $this->fail('Expected an invalid amount.');
    } catch (InvalidAmountException $e) {
        expect($e->context()['reason'])->toBe($reason);
    }

    expect(Posting::query()->count())->toBe(0);
})->with([
    'negative int' => [-100, 'negative'],
    'negative string' => ['-1.00', 'negative'],
    'zero' => [0, 'zero'],
]);

it('refuses an unknown account', function () {
    walletAccounts();

    expect(fn () => Ledger::transfer('wallet.user42', 'wallet.nobody', 100))
        ->toThrow(UnknownAccountException::class);
});

it('posts a guarded transfer when the guard passes', function () {
    walletAccounts();
    fund('wallet.user42', 1_000);
    $seen = null;

    $result = Ledger::transferGuarded('wallet.user42', 'wallet.user77', 500,
        guard: function (int $balance) use (&$seen): void {
            $seen = $balance;
        });

    expect($seen)->toBe(1_000)
        ->and($result->replayed)->toBeFalse()
        ->and(Ledger::balance('wallet.user42'))->toBe(500);
});

it('rolls back and rethrows when the guard refuses', function () {
    walletAccounts();
    fund('wallet.user42', 400);

    expect(fn () => Ledger::transferGuarded('wallet.user42', 'wallet.user77', 500, floorAt(500)))
        ->toThrow(InsufficientFundsForTest::class);

    expect(Ledger::balance('wallet.user42'))->toBe(400)
        ->and(Ledger::balance('wallet.user77'))->toBe(0)
        ->and(Entry::query()->count())->toBe(1);
});

it('locks the source account row before reading the balance', function () {
    walletAccounts();
    fund('wallet.user42', 1_000);

    $statements = [];
    DB::connection(config('ledgerkit.connection'))->listen(function ($query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    Ledger::transferGuarded('wallet.user42', 'wallet.user77', 500, floorAt(500));

    $lock = collect($statements)->search(fn (string $sql) => str_contains($sql, 'ledger_accounts')
        && (str_contains($sql, 'for update') || str_contains($sql, 'for no key update')));
    $sum = collect($statements)->search(fn (string $sql) => str_contains($sql, 'sum(amount)'));

    expect($lock)->not->toBeFalse()
        ->and($sum)->toBeGreaterThan($lock);
});

it('replays a guarded retry without asking the guard again', function () {
    walletAccounts();
    fund('wallet.user42', 500);

    $first = Ledger::transferGuarded('wallet.user42', 'wallet.user77', 500, floorAt(500), idempotencyKey: 'fee-1');

    // The balance is now spent, so the guard would refuse; the retry must
    // still return the transfer that already happened.
    $retry = Ledger::transferGuarded('wallet.user42', 'wallet.user77', 500, floorAt(500), idempotencyKey: 'fee-1');

    expect($retry->replayed)->toBeTrue()
        ->and($retry->entry->id)->toBe($first->entry->id)
        ->and(Ledger::balance('wallet.user42'))->toBe(0);
});

it('checks currencies before taking the lock or calling the guard', function () {
    walletAccounts();
    $called = false;

    expect(fn () => Ledger::transferGuarded('wallet.user42', 'wallet.eur', 100,
        function () use (&$called): void {
            $called = true;
        }))->toThrow(CurrencyMismatchException::class);

    expect($called)->toBeFalse();
});

it('lets a guarded transfer into an account through while that account guards its own transfer', function () {
    walletAccounts();
    fund('wallet.user42', 1_000);
    fund('wallet.user77', 1_000);

    $name = config('ledgerkit.connection');
    config(["database.connections.{$name}_competitor" => config("database.connections.{$name}")]);
    $competitor = DB::connection("{$name}_competitor");
    $pgsql = $competitor->getDriverName() === 'pgsql';

    // While user77's guard runs, its account row lock is held. Another
    // connection sends user42's money to user77 at that moment: its posting
    // insert must not wait on user77's lock, or two transfers in opposite
    // directions wait on each other and one dies as a deadlock. On MySQL the
    // posting's foreign key check locks the (id, currency) index entry, not
    // the primary key row that FOR UPDATE holds, so it gets through there too.
    Ledger::transferGuarded('wallet.user77', 'wallet.user42', 300,
        function () use ($name, $competitor, $pgsql): void {
            config(['ledgerkit.connection' => "{$name}_competitor"]);
            $competitor->statement($pgsql ? "SET lock_timeout = '500ms'" : 'SET SESSION innodb_lock_wait_timeout = 1');

            try {
                Ledger::transferGuarded('wallet.user42', 'wallet.user77', 200, floorAt(200));
            } finally {
                $competitor->statement($pgsql ? 'SET lock_timeout = 0' : 'SET SESSION innodb_lock_wait_timeout = 50');
                config(['ledgerkit.connection' => $name]);
            }
        });

    expect(Ledger::balance('wallet.user42'))->toBe(1_100)
        ->and(Ledger::balance('wallet.user77'))->toBe(900);
});

it('runs opposite guarded transfers from two connections at once without a deadlock', function () {
    walletAccounts();
    fund('wallet.user42', 1_000);
    fund('wallet.user77', 1_000);

    $name = config('ledgerkit.connection');

    // Each child process opens its own connection; none may be shared
    // across the fork.
    DB::purge($name);

    $children = [];

    foreach ([['wallet.user42', 'wallet.user77', 300], ['wallet.user77', 'wallet.user42', 200]] as [$from, $to, $amount]) {
        $result = tempnam(sys_get_temp_dir(), 'ledgerkit-transfer-');
        $pid = pcntl_fork();

        if ($pid === 0) {
            $outcome = 'ok';

            try {
                // The pause holds each side's row lock until the other side
                // has taken its own and reached its posting insert, so a lock
                // order that can deadlock does.
                Ledger::transferGuarded($from, $to, $amount, function (int $balance) use ($amount): void {
                    usleep(300_000);
                    floorAt($amount)($balance);
                });
            } catch (Throwable $e) {
                $outcome = $e::class.': '.$e->getMessage();
            }

            file_put_contents($result, $outcome);
            DB::purge($name);

            // Skip PHPUnit's shutdown handlers in the child.
            posix_kill(getmypid(), SIGKILL);
        }

        $children[$pid] = $result;
    }

    $outcomes = [];

    foreach ($children as $pid => $result) {
        pcntl_waitpid($pid, $status);
        $outcomes[] = (string) file_get_contents($result);
        unlink($result);
    }

    expect($outcomes)->toBe(['ok', 'ok'])
        ->and(Ledger::balance('wallet.user42'))->toBe(900)
        ->and(Ledger::balance('wallet.user77'))->toBe(1_100);
})->skip(! function_exists('pcntl_fork'), 'Needs the pcntl extension to run two processes at once.');

it('guards on the committed balance inside a caller transaction that already read it', function () {
    walletAccounts();
    fund('wallet.user42', 1_000);

    $name = config('ledgerkit.connection');
    config(["database.connections.{$name}_competitor" => config("database.connections.{$name}")]);
    $seen = null;
    $refused = false;

    try {
        DB::connection($name)->transaction(function () use ($name, &$seen): void {
            // The first read fixes the transaction's snapshot on MySQL.
            expect(Ledger::balance('wallet.user42'))->toBe(1_000);

            // Another connection spends most of the money and commits.
            config(['ledgerkit.connection' => "{$name}_competitor"]);

            try {
                Ledger::transferGuarded('wallet.user42', 'wallet.user77', 800, floorAt(800));
            } finally {
                config(['ledgerkit.connection' => $name]);
            }

            Ledger::transferGuarded('wallet.user42', 'wallet.user77', 800, function (int $balance) use (&$seen): void {
                $seen = $balance;
                floorAt(800)($balance);
            });
        });
    } catch (InsufficientFundsForTest) {
        $refused = true;
    }

    expect($seen)->toBe(200)
        ->and($refused)->toBeTrue()
        ->and(Ledger::balance('wallet.user42'))->toBe(200)
        ->and(Ledger::balance('wallet.user77'))->toBe(800);
});
