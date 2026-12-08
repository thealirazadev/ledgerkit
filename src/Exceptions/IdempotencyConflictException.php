<?php

namespace LedgerKit\Exceptions;

class IdempotencyConflictException extends LedgerException
{
    public static function forKey(string $key, string $storedFingerprint, string $attemptedFingerprint): self
    {
        return new self(
            "Idempotency key [{$key}] was already used for an entry with different lines; a retry must post the same lines.",
            [
                'idempotency_key' => $key,
                'stored_fingerprint' => $storedFingerprint,
                'attempted_fingerprint' => $attemptedFingerprint,
            ]
        );
    }

    public function errorCode(): string
    {
        return 'idempotency_conflict';
    }
}
