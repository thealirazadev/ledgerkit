<?php

namespace LedgerKit\Exceptions;

use Throwable;

class AlreadyReversedException extends LedgerException
{
    public static function forEntry(string $entryId, ?Throwable $previous = null): self
    {
        return new self(
            "Ledger entry [{$entryId}] has already been reversed; an entry can be reversed once.",
            ['entry_id' => $entryId],
            $previous
        );
    }

    public function errorCode(): string
    {
        return 'already_reversed';
    }
}
