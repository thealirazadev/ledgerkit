<?php

namespace LedgerKit\Exceptions;

class CurrencyMismatchException extends LedgerException
{
    public static function transfer(string $fromCode, string $fromCurrency, string $toCode, string $toCurrency): self
    {
        return new self(
            "Cannot transfer from [{$fromCode}] in {$fromCurrency} to [{$toCode}] in {$toCurrency}; a transfer moves one currency.",
            [
                'from' => $fromCode,
                'from_currency' => $fromCurrency,
                'to' => $toCode,
                'to_currency' => $toCurrency,
            ]
        );
    }

    public function errorCode(): string
    {
        return 'currency_mismatch';
    }
}
