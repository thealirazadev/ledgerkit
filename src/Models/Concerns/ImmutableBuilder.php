<?php

namespace LedgerKit\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use LedgerKit\Exceptions\ImmutableRecordException;

/**
 * Query builder for the append-only ledger models. Reads behave as usual;
 * every write that would reach the table through the model, including the
 * query-level ones that never touch a model instance, throws before any SQL.
 * Rows are written by LedgerService through the plain query builder only.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class ImmutableBuilder extends Builder
{
    /**
     * Query builder writes that Eloquent forwards through __call.
     *
     * @var list<string>
     */
    private const FORWARDED_WRITES = [
        'insert', 'insertgetid', 'insertorignore', 'insertusing', 'insertorignoreusing',
        'updateorinsert', 'updatefrom', 'incrementeach', 'decrementeach', 'truncate',
    ];

    public function update(array $values)
    {
        throw $this->refuse('update');
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw $this->refuse('upsert');
    }

    public function touch($column = null)
    {
        throw $this->refuse('touch');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        throw $this->refuse('increment');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw $this->refuse('decrement');
    }

    public function delete()
    {
        throw $this->refuse('delete');
    }

    public function forceDelete()
    {
        throw $this->refuse('delete');
    }

    /**
     * @param  string  $method
     * @param  array<int, mixed>  $parameters
     */
    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), self::FORWARDED_WRITES, true)) {
            throw $this->refuse($method);
        }

        return parent::__call($method, $parameters);
    }

    private function refuse(string $operation): ImmutableRecordException
    {
        return ImmutableRecordException::forOperation($this->getModel()->getTable(), $operation);
    }
}
