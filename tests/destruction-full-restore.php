<?php
declare(strict_types=1);
// Included only by the isolated test harness, never by the website.
if (PHP_SAPI !== 'cli' || !isset($pdo, $audit, $mysql, $payload, $old)) throw new LogicException('Isolated harness required');

$tables = $mysql
    ? $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)
    : $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) if (!preg_match('/^[a-z_]+$/D', $table)) throw new RuntimeException('Unexpected test table');
$pdo->prepare('INSERT INTO personal_data_consents VALUES (?,?,?,?,?)')->execute([702,'project_request',$old,$old,$payload]);
$beforeRestore = [];
foreach ($tables as $table) $beforeRestore[$table] = $pdo->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);

// Actual full SQL dump in MySQL; in-memory all-table snapshot in SQLite.
$dump = null;
if ($mysql) {
    auditCheck($pdo->query('SELECT DATABASE()')->fetchColumn() === 'destruction_audit_test', 'full restore restricted to synthetic database');
    $expectedDir = realpath((string)getenv('VEGA_AUDIT_TEST_DATADIR'));
    $actualDir = $pdo->query('SELECT @@datadir')->fetchColumn();
    if (!$expectedDir || strcasecmp(rtrim(str_replace('\\','/',(string)$actualDir),'/'),rtrim(str_replace('\\','/',$expectedDir),'/')) !== 0) throw new RuntimeException('Wrong full-restore server');
    $bin = 'D:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/';
    $process = proc_open([$bin.'mysqldump.exe','--no-defaults','--protocol=TCP','--host=127.0.0.1','--port=33383','--user=root','--single-transaction','--skip-lock-tables','--set-gtid-purged=OFF','--no-tablespaces','--skip-comments','--column-statistics=0','destruction_audit_test'],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot create synthetic dump');
    $dump = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0 || $dump === false || $dump === '') throw new RuntimeException('Synthetic dump failed: '.$err);
}

$erasedRun=$audit->start();
auditCheck($audit->eraseBatch($erasedRun,'consents')===1,'pre-rollback actual erasure committed');
$audit->finish($erasedRun);
$savedDocs=$audit->documents($erasedRun,'TEST OPERATOR','TEST ADDRESS');
$oldEvent=$pdo->query("SELECT * FROM destruction_events WHERE run_id='$erasedRun'")->fetch(PDO::FETCH_ASSOC);
if (!$savedDocs || !$oldEvent) throw new RuntimeException('Missing pre-rollback proof');

// Preserve proof OUTSIDE the database being restored, before starting restoration.
$external = [];
foreach (['destruction_runs','destruction_events','destruction_instances','destruction_restorations'] as $table) {
    $external[$table]=$pdo->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
}
$exportText=json_encode($external,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
$exportRoot=$mysql ? $expectedDir : sys_get_temp_dir();
$exportFile=tempnam($exportRoot,'vega-audit-export-');
if ($exportFile===false) throw new RuntimeException('Cannot preserve test export');
@chmod($exportFile,0600);
try {
    $bundle=json_encode(['act'=>$savedDocs['act_html'],'csv'=>$savedDocs['journal_csv'],'audit'=>$external],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    if (file_put_contents($exportFile,$bundle,LOCK_EX)!==strlen($bundle)) throw new RuntimeException('Incomplete external test export');
    $bundleHash=hash_file('sha256',$exportFile);

    if ($mysql) {
        // Only fixed isolated server/database checked above. No migrate.php/bd.php.
        $process=proc_open([$bin.'mysql.exe','--no-defaults','--protocol=TCP','--host=127.0.0.1','--port=33383','--user=root','--default-character-set=utf8mb4','--database=destruction_audit_test'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('Cannot start synthetic restore');
        $offset=0;
        while ($offset<strlen($dump)) {
            $written=fwrite($pipes[0],substr($dump,$offset));
            if ($written===false || $written===0) throw new RuntimeException('Synthetic restore input failed');
            $offset+=$written;
        }
        fclose($pipes[0]);
        $stdout=stream_get_contents($pipes[1]); $stderr=stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process)!==0) throw new RuntimeException('Synthetic full restore failed: '.$stderr);
    } else {
        $pdo->exec('PRAGMA foreign_keys=OFF');
        $pdo->beginTransaction();
        try {
            foreach ($tables as $table) $pdo->exec("DELETE FROM $table");
            foreach ($beforeRestore as $table=>$rows) foreach ($rows as $row) {
                $columns=array_keys($row);
                foreach ($columns as $column) if (!preg_match('/^[a-z_]+$/D',$column)) throw new RuntimeException('Unexpected fixture column');
                $query=$pdo->prepare("INSERT INTO $table (`".implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')');
                $query->execute(array_values($row));
            }
            $pdo->commit();
        } catch(Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        finally { $pdo->exec('PRAGMA foreign_keys=ON'); }
    }

    // Verify ALL tables, including generations, restoration receipts and audit.
    foreach ($beforeRestore as $table=>$rows) {
        $actual=$pdo->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
        $encode=static function(array $data):array {
            $result=array_map(static fn(array $r):string=>json_encode(array_map(static fn($v)=>$v===null?null:(string)$v,$r),JSON_THROW_ON_ERROR),$data);
            sort($result,SORT_STRING); return $result;
        };
        auditCheck($encode($rows)===$encode($actual),'full snapshot restored: '.$table);
    }
    $afterRollback=new DestructionAudit($pdo);
    auditError(fn()=>$afterRollback->documents($erasedRun,'TEST OPERATOR','TEST ADDRESS'),'rolled-back run cannot be regenerated or claimed by live DB');
    auditCheck((int)$pdo->query("SELECT COUNT(*) FROM destruction_events WHERE event_id='{$oldEvent['event_id']}'")->fetchColumn()===0,'pre-rollback event really absent from restored journal');
    auditCheck(hash_file('sha256',$exportFile)===$bundleHash,'external act/CSV/audit bundle survives database rollback unchanged');
    $preserved=json_decode(file_get_contents($exportFile),true,512,JSON_THROW_ON_ERROR);
    auditCheck($preserved['act']===$savedDocs['act_html'] && $preserved['csv']===$savedDocs['journal_csv'],'saved documents remain historical proof, not a new live claim');

    // Fresh restore procedure ID must come from outside the rolled-back snapshot.
    $restorationId=bin2hex(random_bytes(16));
    auditCheck($afterRollback->registerRestoredInstances($restorationId,'consent',[702])===1,'full rollback restored row registered under fresh generation');
    $secondRun=$afterRollback->start();
    auditCheck($afterRollback->eraseBatch($secondRun,'consents')===1,'expired row rediscovered and actually erased after full rollback');
    $afterRollback->finish($secondRun);
    $newEvent=$pdo->query("SELECT * FROM destruction_events WHERE run_id='$secondRun'")->fetch(PDO::FETCH_ASSOC);
    auditCheck($newEvent && $newEvent['subject_ref']===$oldEvent['subject_ref'] && $newEvent['instance_id']!==$oldEvent['instance_id'] && $newEvent['event_id']!==$oldEvent['event_id'] && $secondRun!==$erasedRun,'new confirmation distinguished by instance/event/run, not old PK alone');
    auditCheck($afterRollback->documents($secondRun,'TEST','TEST')!==null,'new act comes only from post-restore committed deletion');
    $empty=$afterRollback->start();
    auditCheck($afterRollback->eraseBatch($empty,'consents')===0,'ordinary repeat after full-restore cleanup has no duplicate');
    $afterRollback->finish($empty);
    auditCheck($afterRollback->documents($empty,'TEST','TEST')===null,'no speculative repeat act after full restore');
    foreach ($markers as $marker) auditCheck(!str_contains($exportText,$marker),'external technical audit export has no client marker');
} finally {
    // Remove only the temporary synthetic export created by this test.
    if (is_file($exportFile) && !unlink($exportFile)) throw new RuntimeException('Cannot remove synthetic export');
}
