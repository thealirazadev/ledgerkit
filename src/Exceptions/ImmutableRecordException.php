<?php

namespace LedgerKit\Exceptions;

class ImmutableRecordException extends LedgerException
{
    public static function forOperation(string $table, string $operation, int|string|null $key = null): self
    {
        return new self(
            "Rows in {$table} are immutable; {$operation} is not allowed. Corrections are reversing entries.",
            ['table' => $table, 'operation' => $operation, 'key' => $key]
        );
    }

    public function errorCode(): string
    {
        return 'immutable_record';
    }
}
