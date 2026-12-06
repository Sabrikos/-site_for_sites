<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/services/PublicAssets.php';
$checks = 0;
function check(bool $ok, string $message): void {
    global $checks; ++$checks;
    if (!$ok) throw new RuntimeException($message);
}
$root = sys_get_temp_dir() . '/vega-assets-' . bin2hex(random_bytes(6));
foreach (['services', 'scripts', 'assets/fonts', 'portfolio/tiho/assets'] as $dir) mkdir($root . '/' . $dir, 0700, true);
try {
    copy(dirname(__DIR__) . '/services/PublicAssets.php', $root . '/services/PublicAssets.php');
    copy(dirname(__DIR__) . '/scripts/build-asset-versions.php', $root . '/scripts/build-asset-versions.php');
    file_put_contents($root . '/assets/fonts/demo.woff2', 'font-A');
    file_put_contents($root . '/styles.css', 'p{color:red}@font-face{src:url("assets/fonts/demo.woff2")}svg{fill:url(#gradient)}');
    file_put_contents($root . '/portfolio/tiho/assets/logo.png', 'image-unchanged');
    file_put_contents($root . '/portfolio/tiho/assets/fonts.css', 'p{color:inherit}');
    $html = '<link href="../../styles.css?v=old"><link href="assets/logo.png?v=1"><img src="assets/logo.png"><img srcset="assets/logo.png 1x, assets/logo.png 2x"><script src="https://example.test/a.js"></script>';
    file_put_contents($root . '/portfolio/tiho/index.html', $html);
    $run = static function (string $mode) use ($root): int {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/build-asset-versions.php') . ' ' . $mode;
        exec($command, $output, $status); return $status;
    };
    check($run('--write') === 0, 'Initial build');
    check($run('--check') === 0, 'Idempotent check');
    $manifest = json_decode(file_get_contents($root . '/assets/asset-versions.json'), true)['files'];
    $htmlAfter = file_get_contents($root . '/portfolio/tiho/index.html');
    $logo = substr(hash('sha256', 'image-unchanged'), 0, 12);
    check(substr_count($htmlAfter, 'assets/logo.png?v=' . $logo) === 2, 'Favicon and image share one version');
    check(str_contains($htmlAfter, 'srcset="assets/logo.png 1x, assets/logo.png 2x"'), 'Unmanaged srcsets are untouched');
    check(str_contains($htmlAfter, 'https://example.test/a.js'), 'External URLs unchanged');
    check(str_contains(file_get_contents($root . '/styles.css'), 'url(#gradient)'), 'SVG fragment unchanged');
    check(file_get_contents($root . '/portfolio/tiho/assets/logo.png') === 'image-unchanged', 'Image bytes unchanged');
    $oldCssVersion = $manifest['styles.css']['version'];
    $oldTime = filemtime($root . '/assets/fonts/demo.woff2');
    touch($root . '/assets/fonts/demo.woff2', $oldTime + 10);
    check($run('--check') === 0, 'Upload timestamp changes do not invalidate manifest');
    check($run('--write') === 0, 'Metadata refresh');
    $touchManifest = json_decode(file_get_contents($root . '/assets/asset-versions.json'), true)['files'];
    check($touchManifest['styles.css']['version'] === $oldCssVersion, 'Touch does not change content URL');
    file_put_contents($root . '/assets/fonts/demo.woff2', 'font-B');
    touch($root . '/assets/fonts/demo.woff2', $oldTime + 10);
    check($run('--check') === 1, 'Same size/mtime edit detected');
    check($run('--write') === 0 && $run('--check') === 0, 'Rebuild after dependency change');
    $new = json_decode(file_get_contents($root . '/assets/asset-versions.json'), true)['files'];
    check($new['styles.css']['version'] !== $oldCssVersion, 'Font invalidates CSS version');
    check(str_contains(file_get_contents($root . '/portfolio/tiho/index.html'), '../../styles.css?v=' . $new['styles.css']['version']), 'CSS invalidates HTML reference');
    check(PublicAssets::replaceVersion('a.js?lang=ru&v=old&debug=1#part', '123') === 'a.js?lang=ru&debug=1&v=123#part', 'Query and fragment preserved');
    foreach (['https://example.test/a.js', '//example.test/a.js', '#gradient', '../styles.css', '/services/secret.js', '/assets/%2e%2e/%2e%2e/secret.js', '/assets/a%00.js', '/styles.php'] as $url) {
        check(PublicAssets::resolve($url, 'index.php', $root) === null, 'Reject unsafe/nonpublic URL');
    }
    check(PublicAssets::resolve('../../styles.css', 'portfolio/tiho/index.html', $root)['key'] === 'styles.css', 'Nested relative path');
    file_put_contents($root . '/styles.css', '@import "styles.css";');
    $before = file_get_contents($root . '/portfolio/tiho/index.html');
    check($run('--write') === 2, 'Unsupported imports fail before writes');
    check(file_get_contents($root . '/portfolio/tiho/index.html') === $before, 'No partial rewrite on validation failure');
    echo "PASS: $checks checks, isolated fixture, no database/network\n";
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) { if ($entry->isDir()) rmdir($entry->getPathname()); else unlink($entry->getPathname()); }
    rmdir($root);
}
