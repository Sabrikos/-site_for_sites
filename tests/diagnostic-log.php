<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../services/DiagnosticLog.php';

function checkDiagnostic(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    echo 'PASS: ' . $label . PHP_EOL;
}
$now = new DateTimeImmutable('2026-11-23 15:00:00', new DateTimeZone('UTC'));
$line = DiagnosticLog::line('Chat endpoint failed', [
    'type' => 'PDOException', 'error' => 'synthetic-private-error',
    'phone' => 'synthetic-phone', 'conversation_id' => 12345, 'token' => 'synthetic-secret',
], $now);
checkDiagnostic(str_contains($line, 'PDOException') && !str_contains($line, 'synthetic-') && !str_contains($line, '12345'), 'only permitted technical context survives');
checkDiagnostic(!str_contains(DiagnosticLog::line("synthetic-private-event\nnew line", ['type'=>'PDOException'], $now), 'synthetic-'), 'unknown event text cannot leak into log');
foreach (['type', 'method', 'status', 'kind', 'error_code'] as $field) {
    $event = ['type'=>'Chat endpoint failed','method'=>'Telegram request failed','status'=>'AI transport unavailable','kind'=>'Website notification delivery failed','error_code'=>'Telegram API rejected request'][$field];
    checkDiagnostic(!str_contains(DiagnosticLog::line($event, [$field=>'synthetic-private-value'], $now), 'synthetic-private-value'), 'reject invalid ' . $field);
}
$line=DiagnosticLog::line('Telegram request failed', ['method'=>'sendMessage','http_code'=>503], $now);
checkDiagnostic(str_contains($line, '503') && str_contains($line, 'sendMessage'), 'valid method and numeric HTTP code preserved');
checkDiagnostic(str_starts_with(DiagnosticLog::line('Chat endpoint failed', [], new DateTimeImmutable('2026-11-23 03:00:00+03:00')), '[2026-11-23 00:00:00 UTC]'), 'timestamps normalized to UTC');

$directory = sys_get_temp_dir() . '/vega-diagnostic-test-' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) throw new RuntimeException('Cannot create isolated fixture');
try {
    foreach (['app.log','unrelated.log','diagnostic-2026-11-09.log','diagnostic-2026-11-10.log','diagnostic-2026-11-23.log','diagnostic-2026-02-31.log'] as $name) {
        file_put_contents($directory . '/' . $name, 'synthetic fixture');
    }
    $before=[];
    foreach (glob($directory . '/*') as $file) $before[basename($file)]=hash_file('sha256',$file);
    $preview=DiagnosticLog::maintain($directory,false,$now);
    $after=[];
    foreach (glob($directory . '/*') as $file) $after[basename($file)]=hash_file('sha256',$file);
    checkDiagnostic($preview['expired_files']===1 && $preview['deleted_files']===0 && $before===$after, 'dry run makes no file changes');
    $result=DiagnosticLog::maintain($directory,true,$now);
    checkDiagnostic($result['deleted_files']===1 && !is_file($directory.'/diagnostic-2026-11-09.log') && is_file($directory.'/diagnostic-2026-11-10.log'), '14 calendar dates retained at exact boundary');
    checkDiagnostic(is_file($directory.'/app.log') && is_file($directory.'/unrelated.log') && is_file($directory.'/diagnostic-2026-02-31.log'), 'legacy unrelated and invalid-date files untouched');
    checkDiagnostic(DiagnosticLog::maintain($directory,true,$now)['deleted_files']===0, 'repeated cleanup is idempotent');
    DiagnosticLog::write($directory,'Chat endpoint failed',['type'=>'RuntimeException','phone'=>'synthetic-private-phone']);
    $written=$directory.'/diagnostic-'.gmdate('Y-m-d').'.log';
    checkDiagnostic(is_file($written) && !str_contains(file_get_contents($written),'synthetic-private-phone'), 'actual writer uses filtered daily file');
} finally {
    // Remove only immediate synthetic fixture files from our fresh random directory.
    foreach (glob($directory . '/*') ?: [] as $file) if (is_file($file) && !is_link($file)) unlink($file);
    rmdir($directory);
}
echo "No database, existing application logs or external services were used.\n";
