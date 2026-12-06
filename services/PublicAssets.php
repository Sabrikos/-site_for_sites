<?php
declare(strict_types=1);

/** Content versions for public files only. No database or request data is used. */
final class PublicAssets
{
    private const EXTENSIONS = ['css', 'js', 'png', 'jpg', 'jpeg', 'webp', 'avif', 'gif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp4', 'webm'];
    private static ?array $manifest = null;
    private static array $versions = [];

    public static function root(): string
    {
        return dirname(__DIR__);
    }

    /** Returns null for external URLs, fragments, dynamic endpoints or missing files. */
    public static function resolve(string $url, string $from = 'index.php', ?string $root = null): ?array
    {
        if ($url === '' || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|#)~i', $url) || str_contains($url, '\\')) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || isset($parts['host']) || !isset($parts['path'])) {
            return null;
        }
        $path = rawurldecode($parts['path']);
        if (str_contains($path, "\0") || str_contains($path, '\\')) {
            return null;
        }
        $segments = [];
        $relative = str_starts_with($path, '/') ? substr($path, 1) : dirname($from) . '/' . $path;
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.') continue;
            if ($segment === '..') {
                if (!$segments) return null;
                array_pop($segments);
            } else {
                $segments[] = $segment;
            }
        }
        $key = implode('/', $segments);
        if (!in_array(strtolower(pathinfo($key, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) return null;
        if (str_contains($key, '/') && !preg_match('~^(?:assets/|portfolio/(?:tiho|apex-detailing|ramen-404)/)~', $key)) return null;
        if (preg_match('~(?:^|/)(?:\.[^/]*|node_modules|storage|services|admin|api|deploy|tests)(?:/|$)~', $key)) return null;
        $root = realpath($root ?? self::root());
        if ($root === false) return null;
        $file = realpath($root . '/' . $key);
        if ($file === false || !is_file($file) || !str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $root) . '/')) return null;
        return ['key' => $key, 'file' => $file, 'parts' => $parts];
    }

    public static function replaceVersion(string $url, string $version): string
    {
        [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$path, $query] = array_pad(explode('?', $base, 2), 2, '');
        $query = array_values(array_filter(explode('&', $query), static fn(string $part): bool => $part !== '' && rawurldecode(explode('=', $part, 2)[0]) !== 'v'));
        $query[] = 'v=' . $version;
        return $path . '?' . implode('&', $query) . ($fragment !== null ? '#' . $fragment : '');
    }

    public static function url(string $url): string
    {
        $asset = self::resolve($url);
        if ($asset === null) return $url;
        $key = $asset['key'];
        if (!isset(self::$versions[$key])) {
            if (self::$manifest === null) {
                $file = self::root() . '/assets/asset-versions.json';
                $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
                self::$manifest = is_array($decoded) ? ($decoded['files'] ?? []) : [];
            }
            $entry = self::$manifest[$key] ?? null;
            // The build manifest is authoritative and portable across upload timestamps.
            // Run build --check/--write before deployment, including same-size edits.
            self::$versions[$key] = is_array($entry)
                && preg_match('/^[a-f0-9]{12}$/D', $entry['version'] ?? '')
                ? $entry['version'] : substr(hash_file('sha256', $asset['file']), 0, 12);
        }
        return self::replaceVersion($url, self::$versions[$key]);
    }
}

/** Escape only at the HTML attribute boundary. */
function vegaAssetUrl(string $url): string
{
    return htmlspecialchars(PublicAssets::url($url), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
