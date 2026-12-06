<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../services/RateLimitMaintenance.php';
// In-memory SQLite only: no bd.php, production connection or external calls.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach (['app_rate_limits','assistant_limits'] as $table) {
    $pdo->exec("CREATE TABLE $table (bucket TEXT PRIMARY KEY, hits INTEGER NOT NULL, expires_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX idx_{$table}_expiry ON $table(expires_at)");
}
function checkRateCleanup(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS: ' . $label . PHP_EOL;
}
$now = 1800000000;
foreach (['app_rate_limits','assistant_limits'] as $table) {
    $insert=$pdo->prepare("INSERT INTO $table(bucket,hits,expires_at) VALUES (?,?,?)");
    for ($i=0;$i<1003;$i++) $insert->execute([hash('sha256','expired'.$i),7,date('Y-m-d H:i:s',$now-1)]);
    $insert->execute(['boundary',5,date('Y-m-d H:i:s',$now)]);
    $insert->execute(['active-blocked',30,date('Y-m-d H:i:s',$now+1)]);
    $insert->execute(['active-available',2,date('Y-m-d H:i:s',$now+3600)]);
}
$snapshot=fn()=>[$pdo->query('SELECT * FROM app_rate_limits ORDER BY bucket')->fetchAll(PDO::FETCH_ASSOC), $pdo->query('SELECT * FROM assistant_limits ORDER BY bucket')->fetchAll(PDO::FETCH_ASSOC)];
$before=$snapshot();
$preview=RateLimitMaintenance::run($pdo,false,$now);
checkRateCleanup($preview['app_rate_limits']['expired_records']===1004 && $preview['assistant_limits']['expired_records']===1004 && $snapshot()===$before, 'dry run counts expired records without changing either table');
$result=RateLimitMaintenance::run($pdo,true,$now);
checkRateCleanup($result['app_rate_limits']['deleted_records']===1004 && $result['assistant_limits']['deleted_records']===1004, 'all batches and exact expiry boundary removed');
foreach (['app_rate_limits','assistant_limits'] as $table) {
    $rows=$pdo->query("SELECT bucket,hits FROM $table ORDER BY bucket")->fetchAll(PDO::FETCH_KEY_PAIR);
    checkRateCleanup($rows===['active-available'=>2,'active-blocked'=>30], 'active counters and hits unchanged: '.$table);
}
checkRateCleanup(RateLimitMaintenance::run($pdo,true,$now)['app_rate_limits']['deleted_records']===0, 'cleanup can safely repeat');
// Force an error in the second table: the first deletion must roll back too.
foreach (['app_rate_limits','assistant_limits'] as $table) {
    $insert=$pdo->prepare("INSERT INTO $table VALUES ('rollback',1,?)"); $insert->execute([date('Y-m-d H:i:s',$now-1)]);
}
$pdo->exec("CREATE TRIGGER fail_cleanup BEFORE DELETE ON assistant_limits BEGIN SELECT RAISE(ABORT,'synthetic failure'); END");
$before=$snapshot();
try { RateLimitMaintenance::run($pdo,true,$now); throw new RuntimeException('Expected failure missing'); } catch (PDOException) {}
checkRateCleanup(!$pdo->inTransaction() && $snapshot()===$before, 'failure rolls back both tables');
$pdo->exec('DROP TRIGGER fail_cleanup');
$pdo->beginTransaction();
try { RateLimitMaintenance::run($pdo,true,$now); throw new RuntimeException('Nested transaction accepted'); } catch (LogicException) {}
checkRateCleanup($pdo->inTransaction(), 'caller transaction is not committed or rolled back');
$pdo->rollBack();
echo "Only synthetic in-memory records were used.\n";
