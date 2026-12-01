<?php

namespace LedgerKit\Models\Concerns;

use LedgerKit\Exceptions\ImmutableRecordException;

/**
 * Read-only Eloquent models for append-only ledger rows. This is the first
 * line of defense, raised before any SQL; the database triggers are the real
 * enforcement wherever the engine has them.
 */
trait Immutable
{
    public function newEloquentBuilder($query): ImmutableBuilder
    {
        return new ImmutableBuilder($query);
    }

    public function save(array $options = []): bool
    {
        throw ImmutableRecordException::forOperation(
            $this->getTable(),
            $this->exists ? 'update' : 'insert',
            $this->exists ? $this->getKey() : null,
        );
    }

    /**
     * Refused before fill(), so the caller sees immutable_record rather than
     * a mass assignment error about the attributes it tried to change.
     */
    public function update(array $attributes = [], array $options = []): bool
    {
        throw ImmutableRecordException::forOperation($this->getTable(), 'update', $this->getKey());
    }

    public function delete(): ?bool
    {
        throw ImmutableRecordException::forOperation($this->getTable(), 'delete', $this->getKey());
    }

    /**
     * Model::increment() and decrement() write through the query directly,
     * without save().
     */
    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        throw ImmutableRecordException::forOperation($this->getTable(), $method, $this->getKey());
    }
}
