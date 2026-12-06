<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../services/SessionStorage.php';
function checkSession(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS: ' . $label . PHP_EOL;
}
$now = 1800000000;
checkSession(!SessionStorage::expired($now - 86399, $now), 'session survives before 24-hour boundary');
checkSession(SessionStorage::expired($now - 86400, $now), 'session expires at 24-hour boundary');
checkSession(SessionStorage::expired(null,$now) && SessionStorage::expired($now+1,$now), 'missing and future timestamps rejected');
$directory=sys_get_temp_dir().'/vega-session-fixture-'.bin2hex(random_bytes(8));
mkdir($directory,0700);
$old=$directory.'/sess_'.str_repeat('a',26);
$fresh=$directory.'/sess_'.str_repeat('b',26);
$busy=$directory.'/sess_'.str_repeat('c',26);
$foreign=$directory.'/unrelated.txt';
$invalid=$directory.'/sess_short';
$held=null;
try {
    foreach ([$old,$fresh,$busy,$foreign,$invalid] as $file) file_put_contents($file,'synthetic');
    touch($old,$now-86400); touch($fresh,$now-86399); touch($busy,$now-90000);
    $held=fopen($busy,'r+b'); flock($held,LOCK_EX);
    $preview=SessionStorage::maintain($directory,false,$now);
    checkSession($preview['expired_files']===1 && $preview['deleted_files']===0 && $preview['busy_files']===1 && is_file($old), 'dry run skips active lock and preserves expired file');
    $result=SessionStorage::maintain($directory,true,$now);
    checkSession($result['deleted_files']===1 && !is_file($old) && is_file($fresh) && is_file($busy), 'cleanup removes only expired unlocked session');
    checkSession(is_file($foreign) && is_file($invalid), 'unrelated files preserved');
    flock($held,LOCK_UN); fclose($held); $held=null;
    checkSession(SessionStorage::maintain($directory,true,$now)['deleted_files']===1, 'previously busy expired session cleaned after unlock');
} finally {
    if (is_resource($held)) { flock($held,LOCK_UN); fclose($held); }
    foreach (glob($directory.'/*') ?: [] as $file) if (is_file($file) && !is_link($file)) unlink($file);
    rmdir($directory);
}
echo "Only isolated synthetic files were used.\n";
