<?php
declare(strict_types=1);

// Deployment preparation only. A web request must never rewrite public files.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/services/PublicAssets.php';

$write = in_array('--write', $argv, true);
if (array_diff(array_slice($argv, 1), ['--write', '--check'])) {
    fwrite(STDERR, "Usage: php scripts/build-asset-versions.php [--check|--write]\n"); exit(2);
}
$root = PublicAssets::root();
$planned = [];
$hashes = [];
$visiting = [];
$used = [];
$cssFiles = glob($root . '/*.css');
$htmlFiles = [];
foreach (['tiho', 'apex-detailing', 'ramen-404'] as $site) {
    foreach (glob($root . '/portfolio/' . $site . '/*.html') as $file) $htmlFiles[] = $file;
    foreach (glob($root . '/portfolio/' . $site . '/*.css') as $file) $cssFiles[] = $file;
    foreach (glob($root . '/portfolio/' . $site . '/assets/*.css') as $file) $cssFiles[] = $file;
}
$keyOf = static fn(string $file): string => substr(str_replace('\\', '/', $file), strlen(str_replace('\\', '/', $root)) + 1);
$version = null;
$rewriteCss = null;
$url = function (string $value, string $from) use (&$version, &$used): string {
    $asset = PublicAssets::resolve($value, $from);
    if ($asset === null) return $value;
    $used[$asset['key']] = $asset['file'];
    return PublicAssets::replaceVersion($value, $version($asset));
};
$rewriteCss = static function (string $text, string $from) use (&$url): string {
    return preg_replace_callback('~url\(\s*([\x22\x27]?)([^)\r\n]*?)\1\s*\)~i', static function (array $m) use ($url, $from): string {
        $original = $m[2];
        $changed = $url($original, $from);
        return $changed === $original ? $m[0] : str_replace($original, $changed, $m[0]);
    }, $text);
};
$version = function (array $asset) use (&$version, &$rewriteCss, &$hashes, &$visiting, &$planned): string {
    $key = $asset['key'];
    if (isset($hashes[$key])) return $hashes[$key];
    if (isset($visiting[$key])) throw new RuntimeException('Cyclic CSS dependency: ' . $key);
    $visiting[$key] = true;
    $contents = file_get_contents($asset['file']);
    if ($contents === false) throw new RuntimeException('Cannot read ' . $key);
    if (str_ends_with($key, '.css')) {
        // No @import is currently used. Fail rather than produce a stale dependency graph.
        if (preg_match('/@import\s/i', $contents)) throw new RuntimeException('Review CSS @import before building: ' . $key);
        $contents = $rewriteCss($contents, $key);
        if ($contents !== file_get_contents($asset['file'])) $planned[$key] = $contents;
    }
    unset($visiting[$key]);
    return $hashes[$key] = substr(hash('sha256', $contents), 0, 12);
};

try {
    foreach ($cssFiles as $file) {
        $key = $keyOf($file);
        $asset = PublicAssets::resolve('/' . $key);
        if ($asset !== null) { $used[$key] = $file; $version($asset); }
    }
    foreach ($htmlFiles as $file) {
        $key = $keyOf($file);
        $before = file_get_contents($file);
        $after = preg_replace_callback('~\b(?:src|href|poster)\s*=\s*([\x22\x27])(.*?)\1~is', static function (array $m) use ($key, $url): string {
            $asset = PublicAssets::resolve($m[2], $key);
            if ($asset === null) return $m[0];
            $extension = strtolower(pathinfo($asset['key'], PATHINFO_EXTENSION));
            // Dynamic catalog/scene images keep their existing shared URLs in JS and HTML.
            // The confirmed TIHO logo alias is the only image normalized here.
            if (!in_array($extension, ['css', 'js', 'woff', 'woff2', 'ttf', 'otf'], true)
                && $asset['key'] !== 'portfolio/tiho/assets/logo.png') return $m[0];
            return str_replace($m[2], $url($m[2], $key), $m[0]);
        }, $before);
        if ($after !== $before) $planned[$key] = $after;
    }
    $phpFiles = array_merge(glob($root . '/*.php'), glob($root . '/partials/*.php'));
    foreach ($phpFiles as $file) {
        preg_match_all('~vegaAssetUrl\([\x22\x27]([^\x22\x27]+)[\x22\x27]\)~', file_get_contents($file), $matches);
        foreach ($matches[1] as $value) $url($value, 'index.php');
    }
    // Validate the entire graph before the first write. Sources are never reformatted.
    ksort($planned);
    if ($write) foreach ($planned as $key => $contents) {
        if (file_put_contents($root . '/' . $key, $contents) === false) throw new RuntimeException('Cannot write ' . $key);
        clearstatcache(true, $root . '/' . $key);
    }
    ksort($used);
    $entries = [];
    foreach ($used as $key => $file) {
        $entries[$key] = ['version' => $hashes[$key], 'bytes' => isset($planned[$key]) ? strlen($planned[$key]) : filesize($file)];
    }
    $manifestPath = $root . '/assets/asset-versions.json';
    $manifest = json_encode(['algorithm' => 'sha256-12', 'files' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $manifestChanged = !is_file($manifestPath) || file_get_contents($manifestPath) !== $manifest;
    if ($write && $manifestChanged && file_put_contents($manifestPath, $manifest) === false) throw new RuntimeException('Cannot write asset manifest');
    echo json_encode(['mode' => $write ? 'write' : 'check', 'changed' => array_keys($planned), 'manifestChanged' => $manifestChanged, 'assets' => count($entries)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(!$write && ($planned || $manifestChanged) ? 1 : 0);
} catch (Throwable $error) { fwrite(STDERR, $error->getMessage() . "\n"); exit(2); }
