<?php

namespace App\Domain\Catalog\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Finds uploaded pictures nobody uses any more.
 *
 * A picture counts as used when its address, or its long random name, stands in ANY text column of the shop's
 * database (products, pages, settings, themes, extensions). When in doubt it is kept.
 */
class UnusedImageService
{
    private const TYPES = 'jpe?g|png|gif|webp|avif|bmp';

    /** Copies in other sizes: name-w320.webp, name-home.webp, name.variants.json */
    private const COPY = '/(?:-(?:w\d{2,4}|xs|sm|md|lg|xl|cart|category|home|large|medium|small|thumb|thumbnail|original)\.(?:'.self::TYPES.')|\.variants\.json)$/i';

    /** Tables that repeat old content and say nothing about use. */
    private const SKIP = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'file_change_logs', 'admin_api_audits', 'storefront_not_found', 'search_logs'];

    /** @return list<string> folders with pictures, without the uploads of extensions */
    public function folders(): array
    {
        return array_values(array_filter(Storage::disk('public')->directories(), fn (string $dir): bool => $dir !== 'extensions'));
    }

    /**
     * Pictures with all their sizes.
     *
     * @return array<string, array{path: string, files: list<string>, bytes: int, changed: int}> by address without ending
     */
    public function pictures(?string $folder = null): array
    {
        $disk = Storage::disk('public');
        $out = [];
        foreach ($folder === null ? $this->folders() : array_intersect($this->folders(), [$folder]) as $dir) {
            foreach ($disk->allFiles($dir) as $file) {
                if (! preg_match('/\.(?:'.self::TYPES.'|variants\.json)$/i', $file)) {
                    continue;
                }
                $copy = preg_match(self::COPY, $file) === 1;
                $key = $copy ? (string) preg_replace(self::COPY, '', $file) : (string) preg_replace('/\.[a-z]+$/i', '', $file);
                $out[$key] ??= ['path' => '', 'files' => [], 'bytes' => 0, 'changed' => 0];
                $out[$key]['files'][] = $file;
                $out[$key]['bytes'] += $disk->size($file);
                $out[$key]['changed'] = max($out[$key]['changed'], $disk->lastModified($file));
                if (! $copy || ($out[$key]['path'] === '' && ! str_ends_with($file, '.json'))) {
                    $out[$key]['path'] = $file;
                }
            }
        }

        return $out;
    }

    /**
     * Every picture the database mentions.
     *
     * @param  string|null  $exceptTables  tables starting with this are left out (the lists of the asking extension)
     * @return array{paths: array<string, true>, names: array<string, true>}
     */
    public function mentioned(?string $exceptTables = null): array
    {
        $paths = $names = [];
        $prefix = DB::getTablePrefix();
        // Only MySQL names its schema like the database. Without a table every picture would look unused.
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        $tables = Schema::getTables($mysql ? DB::connection()->getDatabaseName() : null);
        $read = 0;
        foreach ($tables as $table) {
            $full = (string) $table['name'];
            if ($prefix !== '' && stripos($full, $prefix) !== 0) {
                continue;
            }
            $name = substr($full, strlen($prefix));
            if (in_array($name, self::SKIP, true) || ($exceptTables !== null && str_starts_with($name, $exceptTables))) {
                continue;
            }
            $read++;
            foreach (Schema::getColumns($name) as $column) {
                if (! preg_match('/char|text|json/i', (string) $column['type_name'])) {
                    continue;
                }
                $field = $column['name'];
                $query = DB::table($name)->select($field)->where(function ($q) use ($field): void {
                    foreach (['.jp', '.png', '.gif', '.webp', '.avif', '.bmp'] as $end) {
                        $q->orWhere($field, 'like', '%'.$end.'%');
                    }
                });
                foreach ($query->cursor() as $row) {
                    $text = rawurldecode(str_replace('\\/', '/', (string) $row->{$field}));
                    preg_match_all('~[^\s"\'<>()\\\\,|]+\.(?:'.self::TYPES.')\b~iu', $text, $found);
                    foreach ($found[0] as $hit) {
                        $this->remember($hit, $paths, $names);
                    }
                }
            }
        }

        if ($read === 0) {
            throw new \RuntimeException('The tables of the shop could not be read, so no picture counts as unused.');
        }

        return ['paths' => $paths, 'names' => $names];
    }

    /**
     * @param  array<string, true>  $paths
     * @param  array<string, true>  $names
     */
    private function remember(string $hit, array &$paths, array &$names): void
    {
        $at = strrpos($hit, '/storage/');
        $hit = ltrim($at === false ? preg_replace('~^storage/~', '', ltrim($hit, '/')) : substr($hit, $at + 9), '/');
        foreach ([preg_replace('/\.[a-z]+$/i', '', $hit), preg_replace(self::COPY, '', $hit)] as $key) {
            $key = strtolower((string) $key);
            $base = basename($key);
            $paths[$key] = true;
            // A bare name, or a random one that cannot be somebody else's.
            if (! str_contains($key, '/') || strlen($base) >= 20) {
                $names[$base] = true;
            }
        }
    }

    /** @param  array{paths: array<string, true>, names: array<string, true>}  $mentioned */
    public function isUsed(string $key, array $mentioned): bool
    {
        $key = strtolower($key);

        return isset($mentioned['paths'][$key]) || isset($mentioned['names'][basename($key)]);
    }

    /** @return list<string> the files of one picture; empty when there is no such picture */
    public function filesOf(string $key): array
    {
        $key = trim(str_replace('\\', '/', $key), '/');
        if ($key === '' || str_contains($key, '..') || ! in_array(explode('/', $key)[0], $this->folders(), true)) {
            return [];
        }
        $out = [];
        foreach (Storage::disk('public')->files(dirname($key)) as $file) {
            $mine = preg_match(self::COPY, $file) ? preg_replace(self::COPY, '', $file) : preg_replace('/\.[a-z]+$/i', '', $file);
            if ($mine === $key && preg_match('/\.(?:'.self::TYPES.'|variants\.json)$/i', $file)) {
                $out[] = $file;
            }
        }

        return $out;
    }

    /**
     * Move the files of a picture out of the public folder.
     *
     * @param  list<string>  $files
     */
    public function toTrash(array $files, string $trash): void
    {
        $from = Storage::disk('public');
        $to = Storage::disk('local');
        foreach ($files as $file) {
            $body = $from->get($file);
            if ($body === null || ! $to->put($trash.'/'.$file, $body)) {
                throw ValidationException::withMessages(['file' => 'The picture could not be moved: '.basename($file)]);
            }
        }
        $from->delete($files);
    }

    /** @return list<string> files put back */
    public function fromTrash(string $trash): array
    {
        $from = Storage::disk('local');
        $to = Storage::disk('public');
        $back = [];
        foreach ($from->allFiles($trash) as $file) {
            $path = substr($file, strlen($trash) + 1);
            if (! $to->exists($path)) {
                $to->put($path, (string) $from->get($file));
            }
            $back[] = $path;
        }
        $from->deleteDirectory($trash);

        return $back;
    }
}
