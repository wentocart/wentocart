<?php

namespace App\Domain\Plugin;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Tables an extension owns. Names are fixed so uninstall can drop only those tables.
 * Declare suffixes in app.json "tables". The physical name is x_{vendor}_{name}_{suffix}
 * (hyphens become underscores). Laravel's table prefix is applied by the schema builder.
 */
final class ExtensionTables
{
    /**
     * @return list<string>
     */
    public static function suffixesFromPath(string $path): array
    {
        $file = rtrim($path, '/\\').DIRECTORY_SEPARATOR.'app.json';
        if (! is_file($file)) {
            return [];
        }
        $raw = json_decode((string) file_get_contents($file), true);

        return self::suffixes(is_array($raw) ? ($raw['tables'] ?? []) : []);
    }

    /**
     * @param  mixed  $tables
     * @return list<string>
     */
    public static function suffixes(mixed $tables): array
    {
        $out = [];
        foreach (is_array($tables) ? $tables : [] as $key => $table) {
            // Declared tables are keyed by suffix; the older form is a plain list of suffixes.
            $table = is_array($table) ? $key : $table;
            $suffix = strtolower((string) preg_replace('/[^a-z0-9_]/', '', (string) $table));
            if ($suffix === '' || strlen($suffix) > 40 || in_array($suffix, $out, true)) {
                continue;
            }
            $out[] = $suffix;
        }

        return $out;
    }

    /**
     * Declared table structures from app.json:
     * "tables": {"notes": {"columns": {"product_id": "bigint", "body": "text?"}, "indexes": [["product_id"]]}}
     * A trailing "?" makes a column nullable. Without an "id" column, an auto-increment id is added.
     *
     * @return array<string, array{columns: array<string, array{type: string, length: ?int, nullable: bool}>, indexes: list<list<string>>}>
     */
    public static function definitions(mixed $tables): array
    {
        $out = [];
        foreach (is_array($tables) ? $tables : [] as $suffix => $definition) {
            if (! is_array($definition)) {
                continue;
            }
            $suffix = (string) $suffix;
            if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $suffix) !== 1) {
                throw new InvalidArgumentException('Invalid table name '.$suffix.' in app.json.');
            }
            $columns = [];
            foreach ((array) ($definition['columns'] ?? []) as $column => $spec) {
                if (preg_match('/^[a-z][a-z0-9_]{0,40}$/', (string) $column) !== 1
                    || ! is_string($spec)
                    || preg_match('/^(string|text|longtext|integer|bigint|decimal|boolean|datetime|json)(?::(\d{1,3}))?(\?)?$/', $spec, $m) !== 1
                    || (($m[2] ?? '') !== '' && ($m[1] !== 'string' || (int) $m[2] < 1 || (int) $m[2] > 255))) {
                    throw new InvalidArgumentException('Invalid column '.$suffix.'.'.$column.' in app.json.');
                }
                $columns[(string) $column] = [
                    'type' => $m[1],
                    'length' => ($m[2] ?? '') !== '' ? (int) $m[2] : null,
                    'nullable' => ($m[3] ?? '') === '?',
                ];
            }
            if ($columns === []) {
                throw new InvalidArgumentException('Table '.$suffix.' needs at least one column in app.json.');
            }
            if (isset($columns['id']) && ($columns['id']['nullable'] || ! in_array($columns['id']['type'], ['string', 'bigint'], true))) {
                throw new InvalidArgumentException('Column '.$suffix.'.id must be a required string or bigint.');
            }
            $indexes = [];
            foreach ((array) ($definition['indexes'] ?? []) as $index) {
                $index = array_values((array) $index);
                foreach ($index as $column) {
                    if (! is_string($column) || ! isset($columns[$column]) || in_array($columns[$column]['type'], ['text', 'longtext', 'json'], true)) {
                        throw new InvalidArgumentException('Invalid index on table '.$suffix.' in app.json.');
                    }
                }
                if ($index !== []) {
                    $indexes[] = $index;
                }
            }
            $out[$suffix] = ['columns' => $columns, 'indexes' => $indexes];
        }

        return $out;
    }

    /** Create declared tables and add newly declared columns or indexes. Never drops or changes existing ones. */
    public static function sync(PluginManifest $manifest): void
    {
        foreach ($manifest->tables as $suffix => $definition) {
            $table = self::physicalName($manifest->vendor, $manifest->name, $suffix);
            if (strlen(DB::getTablePrefix().$table) > 63) {
                throw new InvalidArgumentException('Table name '.$table.' is too long. Use a shorter name in app.json.');
            }
            if (! Schema::hasTable($table)) {
                Schema::create($table, function (Blueprint $blueprint) use ($definition): void {
                    if (! isset($definition['columns']['id'])) {
                        $blueprint->id();
                    }
                    foreach ($definition['columns'] as $name => $column) {
                        $added = self::column($blueprint, $name, $column);
                        $name === 'id' ? $added->primary() : $added->nullable($column['nullable']);
                    }
                });
            } else {
                $missing = array_diff_key($definition['columns'], array_flip(Schema::getColumnListing($table)));
                if ($missing !== []) {
                    Schema::table($table, function (Blueprint $blueprint) use ($missing): void {
                        foreach ($missing as $name => $column) {
                            // Existing rows have no value yet, so a later column must accept null.
                            self::column($blueprint, $name, $column)->nullable();
                        }
                    });
                }
            }
            foreach ($definition['indexes'] as $columns) {
                // Short fixed-length name: generated names can exceed the 64 character MySQL limit.
                $name = 'xi_'.substr(hash('sha256', DB::getTablePrefix().$table.':'.implode(',', $columns)), 0, 24);
                if (! Schema::hasIndex($table, $columns) && ! Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
                }
            }
        }
    }

    /** @param  array{type: string, length: ?int, nullable: bool}  $column */
    private static function column(Blueprint $table, string $name, array $column): ColumnDefinition
    {
        return match ($column['type']) {
            'string' => $table->string($name, $column['length'] ?? 191),
            'text' => $table->text($name),
            'longtext' => $table->longText($name),
            'integer' => $table->integer($name),
            'bigint' => $table->unsignedBigInteger($name),
            'decimal' => $table->decimal($name, 18, 6),
            'boolean' => $table->boolean($name),
            'datetime' => $table->dateTime($name),
            'json' => $table->json($name),
        };
    }

    public static function physicalName(string $vendor, string $name, string $suffix): string
    {
        $vendor = str_replace('-', '_', strtolower($vendor));
        $name = str_replace('-', '_', strtolower($name));
        $suffix = strtolower((string) preg_replace('/[^a-z0-9_]/', '', $suffix));
        if ($vendor === '' || $name === '' || $suffix === '') {
            return '';
        }

        return 'x_'.$vendor.'_'.$name.'_'.$suffix;
    }

    /**
     * Hyphens and underscores both become "_" in table names, so two apps can map to the same table
     * (acme-shop + table notes_x and acme + shop-notes table x). Refuse the second one instead of sharing data.
     */
    public static function assertNoCollision(PluginManifest $manifest): void
    {
        $mine = [];
        foreach (array_keys($manifest->tables) as $suffix) {
            $mine[self::physicalName($manifest->vendor, $manifest->name, $suffix)] = $suffix;
        }
        if ($mine === [] || ! Schema::hasTable('plugins')) {
            return;
        }
        $others = \App\Domain\Plugin\Models\InstalledPlugin::query()
            ->where(fn ($q) => $q->where('vendor', '!=', $manifest->vendor)->orWhere('name', '!=', $manifest->name))
            ->get(['vendor', 'name', 'path']);
        foreach ($others as $other) {
            foreach (self::suffixesFromPath((string) $other->path) as $suffix) {
                $table = self::physicalName((string) $other->vendor, (string) $other->name, $suffix);
                if (isset($mine[$table])) {
                    throw new InvalidArgumentException('Table "'.$mine[$table].'" would share storage with '.$other->vendor.'/'.$other->name.'. Rename the table in app.json.');
                }
            }
        }
    }

    /**
     * @param  list<string>  $suffixes
     */
    public static function drop(string $vendor, string $name, array $suffixes): void
    {
        foreach (self::suffixes($suffixes) as $suffix) {
            $table = self::physicalName($vendor, $name, $suffix);
            if ($table !== '' && Schema::hasTable($table)) {
                Schema::drop($table);
            }
        }
    }
}
