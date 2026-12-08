<?php

namespace LedgerKit\Facades;

use Illuminate\Support\Facades\Facade;
use LedgerKit\LedgerService;

/**
 * @method static \LedgerKit\Models\Account createAccount(string $code, string $name, \LedgerKit\AccountType $type, string $currency)
 * @method static \LedgerKit\Models\Account account(string $code)
 * @method static \LedgerKit\EntryDraft entry()
 * @method static \LedgerKit\PostedEntry transfer(\LedgerKit\Models\Account|string $from, \LedgerKit\Models\Account|string $to, int|string $amount, ?string $description = null, ?string $externalRef = null, ?string $actor = null, ?string $idempotencyKey = null)
 * @method static \LedgerKit\PostedEntry transferGuarded(\LedgerKit\Models\Account|string $from, \LedgerKit\Models\Account|string $to, int|string $amount, \Closure $guard, ?string $description = null, ?string $externalRef = null, ?string $actor = null, ?string $idempotencyKey = null)
 * @method static \LedgerKit\PostedEntry reverse(\LedgerKit\Models\Entry|string $entry, ?string $description = null, ?string $actor = null)
 * @method static int balance(\LedgerKit\Models\Account|string $account)
 * @method static int balanceAsOf(\LedgerKit\Models\Account|string $account, \DateTimeInterface $at)
 *
 * @see LedgerService
 */
class Ledger extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return LedgerService::class;
    }
}
