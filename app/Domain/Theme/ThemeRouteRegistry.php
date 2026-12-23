<?php

namespace App\Domain\Theme;

use App\Domain\Security\AdminPath;

/**
 * Protects core/reserved routes and validates/matches theme-declared routes.
 */
class ThemeRouteRegistry
{
    /**
     * @return list<string>
     */
    public function reservedPrefixes(): array
    {
        $configured = (array) config('wento.themes.reserved_route_prefixes', [
            'admin', 'api', 'install', 'installed', 'up', 'storage', 'build', 'setup',
            'sanctum', 'sitemap', 'robots.txt', 'feeds', 'themes', 'plugins', 'clone',
            'download', 'pay', 'auth', 'webmcp',
        ]);

        $admin = strtolower(trim((string) AdminPath::segment()));
        if ($admin !== '') {
            $configured[] = $admin;
        }

        return array_values(array_unique(array_filter(
            array_map(fn ($v) => strtolower(trim((string) $v, " \t\n\r\0\x0B/")), $configured),
            fn (string $v) => $v !== ''
        )));
    }

    /**
     * Validate theme-declared routes against reserved prefixes.
     *
     * @param  list<string>  $routes
     * @return list<string> Validation error messages
     */
    public function conflicts(array $routes): array
    {
        $reserved = $this->reservedPrefixes();
        $errors = [];

        foreach ($routes as $route) {
            $trimmed = strtolower(trim($route, '/'));
            if ($trimmed === '') {
                continue;
            }
            $firstSegment = explode('/', $trimmed, 2)[0];
            if (in_array($firstSegment, $reserved, true)) {
                $errors[] = "Theme route '{$route}' conflicts with reserved core prefix '/{$firstSegment}'.";
            }
        }

        return $errors;
    }

    public function matches(ThemeManifest $theme, string $path): bool
    {
        $normalized = '/'.ltrim(trim($path), '/');
        if ($normalized === '/') {
            return false;
        }

        foreach ($theme->routes as $pattern) {
            $pattern = '/'.ltrim(trim($pattern), '/');
            if ($pattern === $normalized) {
                return true;
            }
            if (str_ends_with($pattern, '/*')) {
                $prefix = substr($pattern, 0, -2);
                if ($normalized === $prefix || str_starts_with($normalized, $prefix.'/')) {
                    return true;
                }
            }
            if (str_contains($pattern, ':') || str_contains($pattern, '{')) {
                $regex = preg_replace('/(:[a-zA-Z0-9_]+|\{[a-zA-Z0-9_]+\})/', '[^/]+', preg_quote($pattern, '#'));
                if ($regex && preg_match('#^'.$regex.'$#', $normalized) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
