<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\ExtensionTables;
use App\Domain\Plugin\PluginManifest;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reads and writes the tables an extension declares in app.json "tables".
 * Table and column names are checked against that declaration, so an extension
 * can never reach core tables or another extension's data.
 */
final class ModuleTables
{
    public function __construct(private PluginManifest $manifest) {}

    /**
     * @param  array<string, mixed>  $where  column => value, or column => list of values
     * @param  array<string, string>  $orderBy  column => asc|desc
     * @return list<array<string, mixed>>
     */
    public function rows(string $table, array $where = [], array $orderBy = [], ?int $limit = null, int $offset = 0): array
    {
        $query = $this->query($table, $where);
        foreach ($orderBy as $column => $direction) {
            $query->orderBy($this->column($table, $column), strtolower($direction) === 'desc' ? 'desc' : 'asc');
        }
        if ($limit !== null) {
            $query->limit(max(1, $limit))->offset(max(0, $offset));
        }

        return $query->get()->map(static fn ($row): array => (array) $row)->all();
    }

    /** @param  array<string, mixed>  $where */
    public function count(string $table, array $where = []): int
    {
        return $this->query($table, $where)->count();
    }

    /** @param  array<string, mixed>  $row */
    public function insert(string $table, array $row): void
    {
        $this->query($table)->insert($this->values($table, $row));
    }

    /** @param  array<string, mixed>  $row */
    public function insertOrIgnore(string $table, array $row): void
    {
        $this->query($table)->insertOrIgnore($this->values($table, $row));
    }

    /**
     * Insert the row, or update it when one with the same id exists.
     *
     * @param  array<string, mixed>  $row
     */
    public function save(string $table, array $row): void
    {
        if (! isset($row['id'])) {
            throw new InvalidArgumentException('save() needs an id.');
        }
        $this->query($table)->updateOrInsert(['id' => $row['id']], $this->values($table, $row));
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, mixed>  $values
     */
    public function update(string $table, array $where, array $values): int
    {
        return $this->query($table, $this->required($where))->update($this->values($table, $values));
    }

    /** @param  array<string, mixed>  $where */
    public function delete(string $table, array $where): int
    {
        return $this->query($table, $this->required($where))->delete();
    }

    public function transaction(callable $callback): mixed
    {
        return DB::transaction(static fn () => $callback());
    }

    /** @param  array<string, mixed>  $where */
    private function query(string $table, array $where = []): Builder
    {
        if (! $this->manifest->can(Capabilities::OWN_TABLES) || ! isset($this->manifest->tables[$table])) {
            throw new InvalidArgumentException('This app did not declare the table '.$table.'.');
        }
        $query = DB::table(ExtensionTables::physicalName($this->manifest->vendor, $this->manifest->name, $table));
        foreach ($where as $column => $value) {
            $column = $this->column($table, $column);
            is_array($value) ? $query->whereIn($column, array_values($value)) : $query->where($column, '=', $value);
        }

        return $query;
    }

    private function column(string $table, int|string $column): string
    {
        if ($column !== 'id' && ! isset($this->manifest->tables[$table]['columns'][$column])) {
            throw new InvalidArgumentException('This app did not declare the column '.$table.'.'.$column.'.');
        }

        return (string) $column;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function values(string $table, array $row): array
    {
        $out = [];
        foreach ($row as $column => $value) {
            $out[$this->column($table, $column)] = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $where
     * @return array<string, mixed>
     */
    private function required(array $where): array
    {
        if ($where === []) {
            throw new InvalidArgumentException('Choose which rows to change.');
        }

        return $where;
    }
}
