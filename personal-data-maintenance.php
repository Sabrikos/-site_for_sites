<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$arguments = array_slice($argv, 1);
if (array_diff($arguments, ['--apply', '--dry-run']) || count($arguments) > 1) {
    fwrite(STDERR, "Usage: php personal-data-maintenance.php [--dry-run|--apply]\n");
    exit(2);
}
$apply = $arguments === ['--apply'];
$audit = null;
$runId = null;
$lock = fopen(sys_get_temp_dir() . '/vega-retention-' . hash('sha256', __DIR__) . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Maintenance already running or lock unavailable.\n");
    exit(1);
}
try {
    require_once __DIR__ . '/services/DiagnosticLog.php';
    // File retention remains independent of database availability.
    $logResult = DiagnosticLog::maintain(__DIR__ . '/storage/logs', $apply);
    echo gmdate('c') . ' DIAGNOSTIC LOGS ' . ($apply ? 'APPLIED ' : 'DRY RUN ')
        . json_encode($logResult, JSON_THROW_ON_ERROR) . PHP_EOL;
    require_once __DIR__ . '/services/SessionStorage.php';
    $sessions = SessionStorage::maintain(SessionStorage::directory(__DIR__), $apply);
    echo gmdate('c') . ' SESSIONS ' . ($apply ? 'APPLIED ' : 'DRY RUN ')
        . json_encode($sessions, JSON_THROW_ON_ERROR) . PHP_EOL;
    require_once __DIR__ . '/bd.php';
    require_once __DIR__ . '/services/RateLimitMaintenance.php';
    $rateLimits = RateLimitMaintenance::run($pdo, $apply);
    echo gmdate('c') . ' RATE LIMITS ' . ($apply ? 'APPLIED ' : 'DRY RUN ')
        . json_encode($rateLimits, JSON_THROW_ON_ERROR) . PHP_EOL;
    require_once __DIR__ . '/services/PersonalDataService.php';
    require_once __DIR__ . '/services/AnalyticsConsentService.php';
    if ($apply) {
        $audit = new DestructionAudit($pdo);
        $runId = $audit->start();
        $result = PersonalDataService::eraseExpired($pdo,$audit,$runId);
        $result['analytics_consents'] = (new AnalyticsConsentService($pdo))->eraseExpired($audit,$runId);
        $audit->finish($runId);
        $result['audit_run_id']=$runId;
    } else {
        $result = PersonalDataService::previewExpired($pdo);
    }
    echo gmdate('c') . ' ' . ($apply ? 'APPLIED ' : 'DRY RUN (no records changed) ')
        . json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    if($audit!==null && $runId!==null){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();try{$audit->finish($runId,true);}catch(Throwable){}}
    // SQL error messages may contain personal data or connection details.
    fwrite(STDERR, gmdate('c') . ' Maintenance failed; check file permissions, database availability and applied migrations. Type: ' . get_class($error) . PHP_EOL);
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
