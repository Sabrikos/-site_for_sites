<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../services/DestructionAudit.php';
// No bd.php. MySQL tests require a separately initialized server/datadir.
$worker = ($argv[1] ?? '') === '--crash-worker';
$mysql = $worker || ($argv[1] ?? '') === '--mysql-isolated';
if (count($argv) > ($mysql ? 2 : 1)) throw new RuntimeException('Invalid arguments');
if ($mysql) {
    $expected = realpath((string)getenv('VEGA_AUDIT_TEST_DATADIR'));
    if (!$expected || !str_contains(str_replace('\\','/',$expected), '/storage/audit-mysql-test-')) throw new RuntimeException('Isolated directory required');
    $pdo = new PDO('mysql:host=127.0.0.1;port=33383;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $actual = $pdo->query('SELECT @@datadir')->fetchColumn();
    if (strcasecmp(rtrim(str_replace('\\','/',(string)$actual),'/'),rtrim(str_replace('\\','/',$expected),'/')) !== 0) throw new RuntimeException('Wrong server: no DDL allowed');
    if ($worker) {
        $pdo->exec('USE destruction_audit_test');
        $childAudit = new DestructionAudit($pdo);
        $childRun = $childAudit->start();
        $changed = $childAudit->eraseBatch($childRun,'analytics',1);
        echo json_encode(['run'=>$childRun,'changed'=>$changed],JSON_THROW_ON_ERROR);
        exit(23); // Actual separate process exits without finish().
    }
    $pdo->exec('CREATE DATABASE destruction_audit_test CHARACTER SET utf8mb4');
    $pdo->exec('USE destruction_audit_test');
    $pdo->exec("SET time_zone = '+00:00'");
} else {
    $pdo = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA foreign_keys = ON');
}
$ddl = file_get_contents(__DIR__.'/../migrations/014_destruction_audit.sql');
if (!$mysql) {
    $ddl = str_replace(['CHARACTER SET ascii COLLATE ascii_bin','ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'], '', $ddl);
    $ddl = preg_replace('/^\s*INDEX idx_destruction_run.*\R/m','',$ddl);
    $ddl = str_replace('UNIQUE KEY uq_destruction_operation','UNIQUE',$ddl);
}
foreach (array_filter(array_map('trim',explode(';',$ddl))) as $sql) $pdo->exec($sql);
$engine = $mysql ? ' ENGINE=InnoDB' : '';
$pk = $mysql ? 'BIGINT UNSIGNED PRIMARY KEY' : 'INTEGER PRIMARY KEY';
$pdo->exec("CREATE TABLE orders (id $pk, customer_name VARCHAR(150) NOT NULL DEFAULT '', phone VARCHAR(30) NOT NULL DEFAULT '', contact_method VARCHAR(16) DEFAULT 'phone', telegram_username VARCHAR(32), project_comment TEXT, status VARCHAR(30) NOT NULL, personal_data_expires_at DATETIME, personal_data_erased_at DATETIME, proof_saved_at DATETIME, obligations_completed_at DATETIME)$engine");
$pdo->exec("CREATE TABLE personal_data_consents (id $pk, purpose_code VARCHAR(64), consent_ended_at DATETIME, retention_until DATETIME, consent_text TEXT)$engine");
$pdo->exec("CREATE TABLE analytics_consent_events (id $pk, retention_until DATETIME, browser_hash VARCHAR(64), consent_text TEXT)$engine");
$pdo->exec("CREATE TABLE chat_conversations (id $pk, linked_order_id BIGINT, personal_data_expires_at DATETIME, user_name VARCHAR(150))$engine");
foreach (['telegram_assignments','chat_admin_reads','chat_admin_presence','chat_assistant_state','chat_messages','telegram_sessions'] as $table) {
    $pdo->exec("CREATE TABLE $table (id $pk, conversation_id BIGINT, body TEXT)$engine");
}
$pdo->exec("CREATE TABLE telegram_profiles (chat_id BIGINT PRIMARY KEY, username VARCHAR(150))$engine");
$pdo->exec("INSERT INTO telegram_profiles VALUES (123456789,'PROFILE_MUST_REMAIN')");
$markers = ['CLIENT_NAME_MARKER','+79990001122','client_marker@example.test','REQUEST_CONTENT_MARKER','CHAT_CONTENT_MARKER','TG_USERNAME_MARKER'];
$payload = implode(' ',$markers);
$old='2000-01-01 00:00:00'; $future='2099-01-01 00:00:00';
function auditCheck(bool $ok,string $label):void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label.PHP_EOL;
}
function auditError(callable $action,string $label):void {
    try { $action(); } catch (Throwable) { auditCheck(true,$label); return; }
    throw new RuntimeException('Expected rejection: '.$label);
}
function auditCount(PDO $p,string $table):int { return (int)$p->query("SELECT COUNT(*) FROM $table")->fetchColumn(); }
function auditTrigger(PDO $p,string $table,string $timing,string $action,string $name):void {
    $sql=$p->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? "CREATE TRIGGER $name $timing $action ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'"
        : "CREATE TRIGGER $name $timing $action ON $table BEGIN SELECT RAISE(ABORT,'synthetic failure'); END";
    $p->exec($sql);
}
function auditOrder(PDO $p,int $id,string $status='new',bool $expired=true,bool $reviewed=false):void {
    global $old,$future,$markers,$payload;
    $p->prepare('INSERT INTO orders (id,customer_name,phone,project_comment,status,personal_data_expires_at,proof_saved_at,obligations_completed_at,contact_method,telegram_username) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id,$markers[0],$markers[1],$payload,$status,$expired?$old:$future,$reviewed?$old:null,$reviewed?$old:null,'telegram',$markers[5]]);
}
$audit=new DestructionAudit($pdo);
auditCheck(!method_exists($audit,'recordConfirmed') && !method_exists($audit,'subjectReference'),'no public assertion of success or subject reference');
$run=$audit->start();
auditError(fn()=>$audit->documents($run,'TEST','TEST'),'unfinished run cannot produce an act');
foreach (['telegram_profiles','unlink','phone:+79990001122','anything'] as $bad) auditError(fn()=>$audit->eraseBatch($run,$bad),'unknown/Telegram/file operation rejected');
auditError(fn()=>$audit->eraseBatch($run,'analytics',501),'bounded batch size');
auditCheck($audit->eraseBatch($run,'analytics')===0 && auditCount($pdo,'destruction_events')===0,'zero selected records: no event');
auditOrder($pdo,154); auditOrder($pdo,155,'in_progress'); auditOrder($pdo,156,'new',false); auditOrder($pdo,157,'completed',true,false);
auditCheck($audit->eraseBatch($run,'order_contacts')===1 && auditCount($pdo,'destruction_events')===2,'real contact/comment erasure: two exact categories');
auditCheck((int)$pdo->query('SELECT COUNT(*) FROM orders WHERE id=154 AND telegram_username IS NULL AND contact_method IS NULL')->fetchColumn()===1,'Telegram username and contact preference erased with contacts');
auditCheck((int)$pdo->query('SELECT COUNT(*) FROM orders WHERE id IN (155,156,157) AND personal_data_erased_at IS NULL')->fetchColumn()===3,'active, unexpired, unreviewed orders protected');
auditCheck($audit->eraseBatch($run,'order_contacts')===0 && auditCount($pdo,'destruction_events')===2,'same run does not duplicate clearing');
auditOrder($pdo,158,'completed',true,true);
auditCheck($audit->eraseBatch($run,'archive_comments')===1,'reviewed archive comment erased separately');
auditCheck($audit->eraseBatch($run,'order_contacts')===1 && auditCount($pdo,'destruction_events')===4,'later contact erasure does not duplicate comment');
$pdo->prepare('INSERT INTO personal_data_consents VALUES (?,?,?,?,?)')->execute([154,'project_request',$old,$old,$payload]);
$pdo->prepare('INSERT INTO personal_data_consents VALUES (?,?,?,?,?)')->execute([155,'project_request',null,$old,$payload]);
auditCheck($audit->eraseBatch($run,'consents')===1,'only ended expired consent removed');
$pdo->prepare('INSERT INTO chat_conversations VALUES (?,?,?,?)')->execute([154,null,$old,$markers[0]]);
foreach (['telegram_assignments','chat_admin_reads','chat_admin_presence','chat_assistant_state','chat_messages','telegram_sessions'] as $table) $pdo->prepare("INSERT INTO $table VALUES (?,?,?)")->execute([1,154,$payload]);
auditCheck($audit->eraseBatch($run,'conversations')===1 && auditCount($pdo,'chat_messages')===0,'chat and dependent rows erased atomically');
auditCheck($pdo->query('SELECT conversation_id FROM telegram_sessions WHERE id=1')->fetchColumn()===null,'local routing detached');
auditCheck(auditCount($pdo,'telegram_profiles')===1,'Telegram profiles untouched');
$audit->finish($run);
$docs=$audit->documents($run,'TEST <OPERATOR>','TEST <ADDRESS>');
auditCheck($docs!==null && str_contains($docs['journal_csv'],'Заявка №154') && str_contains($docs['journal_csv'],'Чат №154') && str_contains($docs['journal_csv'],'Согласие №154'),'same numeric PK distinguished by exact source');
$dump=json_encode($pdo->query('SELECT * FROM destruction_events')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);
foreach ($markers as $m) auditCheck(!str_contains($dump,$m) && !str_contains($docs['act_html'],$m) && !str_contains($docs['journal_csv'],$m),'client marker absent from journal/HTML/CSV');
auditCheck(str_contains($docs['act_html'],'TEST &lt;ADDRESS&gt;') && !str_contains($docs['journal_csv'],'TEST <ADDRESS>'),'operator requisites escaped in act only');
auditCheck(str_contains($docs['act_html'],hash('sha256',$docs['journal_csv'])),'act/export fingerprint matches');
$snapshot=[$pdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(),auditCount($pdo,'destruction_events'),auditCount($pdo,'destruction_runs')];
auditCheck($docs===$audit->documents($run,'TEST <OPERATOR>','TEST <ADDRESS>') && $snapshot===[$pdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(),auditCount($pdo,'destruction_events'),auditCount($pdo,'destruction_runs')],'repeat documents: identical, no mutations');
auditError(fn()=>$audit->eraseBatch($run,'consents'),'closed run refuses erase');
$again=$audit->start();
auditCheck($audit->eraseBatch($again,'order_contacts')===0 && $audit->eraseBatch($again,'consents')===0 && $audit->eraseBatch($again,'conversations')===0,'repeat run does not duplicate');
$audit->finish($again);
auditCheck($audit->documents($again,'TEST','TEST')===null,'empty repeat has no act');
$pdo->prepare('INSERT INTO personal_data_consents VALUES (?,?,?,?,?)')->execute([154,'project_request',$old,$old,$payload]);
$repeat=$audit->start(); $before=auditCount($pdo,'destruction_events');
auditError(fn()=>$audit->eraseBatch($repeat,'consents'),'semantic uniqueness spans runs');
auditCheck(auditCount($pdo,'destruction_events')===$before && (int)$pdo->query('SELECT COUNT(*) FROM personal_data_consents WHERE id=154')->fetchColumn()===1,'duplicate evidence error rolls deletion back');
auditCheck($audit->documents($repeat,'TEST','TEST')===null,'failed-only run: no act');
// Restore procedure: the source keeps its old PK; only explicit registration
// assigns a new instance. Ordinary cleanup never rotates it just to bypass UNIQUE.
$oldConsentEvents=$pdo->query("SELECT * FROM destruction_events WHERE subject_ref='consent:154' ORDER BY event_id")->fetchAll(PDO::FETCH_ASSOC);
$oldInstance=$oldConsentEvents[0]['instance_id'];
$restoreId=bin2hex(random_bytes(16));
auditTrigger($pdo,'destruction_restorations','BEFORE','INSERT','fail_restore_receipt');
auditError(fn()=>$audit->registerRestoredInstances($restoreId,'consent',[154]),'restoration receipt failure propagated');
$pdo->exec('DROP TRIGGER fail_restore_receipt');
auditCheck($pdo->query("SELECT instance_id FROM destruction_instances WHERE subject_ref='consent:154'")->fetchColumn()===$oldInstance && auditCount($pdo,'destruction_restorations')===0,'instance rotation and restoration receipt roll back together');
auditError(fn()=>$audit->registerRestoredInstances($restoreId,'telegram',[154]),'Telegram generations not accepted');
auditError(fn()=>$audit->registerRestoredInstances($restoreId,'consent',[155,999999]),'missing restored source rejects entire registration batch');
auditCheck((int)$pdo->query("SELECT COUNT(*) FROM destruction_instances WHERE subject_ref='consent:155'")->fetchColumn()===0 && auditCount($pdo,'destruction_restorations')===0,'no partial generation changes after failed registration');
$sourceBefore=$pdo->query('SELECT * FROM personal_data_consents WHERE id=154')->fetch(PDO::FETCH_ASSOC);
auditCheck($audit->registerRestoredInstances($restoreId,'consent',[154])===1,'actual restored PK receives new generation');
$newInstance=$pdo->query("SELECT instance_id FROM destruction_instances WHERE subject_ref='consent:154'")->fetchColumn();
auditCheck($newInstance!==$oldInstance && $audit->registerRestoredInstances($restoreId,'consent',[154,154])===0,'same restoration token replay does not rotate again');
auditCheck(auditCount($pdo,'destruction_events')===$before && $sourceBefore===$pdo->query('SELECT * FROM personal_data_consents WHERE id=154')->fetch(PDO::FETCH_ASSOC),'registration itself neither erases source nor asserts destruction');
$restoredRun=$audit->start();
auditCheck($audit->eraseBatch($restoredRun,'consents')===1,'restored same PK can actually be destroyed again');
$audit->finish($restoredRun);
$restoredDocs=$audit->documents($restoredRun,'TEST','TEST');
auditCheck($restoredDocs!==null && substr_count($restoredDocs['act_html'],'<tr><td>')===1 && str_contains($restoredDocs['journal_csv'],$newInstance),'new act includes separate restored instance');
auditCheck($oldConsentEvents===$pdo->query("SELECT * FROM destruction_events WHERE subject_ref='consent:154' AND instance_id='$oldInstance' ORDER BY event_id")->fetchAll(PDO::FETCH_ASSOC) && $docs===$audit->documents($run,'TEST <OPERATOR>','TEST <ADDRESS>'),'old events and old act remain byte-for-byte unchanged');
$restoredRepeat=$audit->start();
auditCheck($audit->eraseBatch($restoredRepeat,'consents')===0,'repeat cleanup after restored erasure has no duplicate');
$audit->finish($restoredRepeat);
auditCheck($audit->documents($restoredRepeat,'TEST','TEST')===null,'repeat restored run has no new act');
$pdo->prepare('INSERT INTO personal_data_consents VALUES (?,?,?,?,?)')->execute([154,'project_request',$old,$old,$payload]);
$nextRestore=bin2hex(random_bytes(16));
auditCheck($audit->registerRestoredInstances($nextRestore,'consent',[154])===1,'second real restoration gets another generation');
auditError(fn()=>$audit->registerRestoredInstances($restoreId,'consent',[154]),'old restoration token cannot rewind a newer generation');
$thirdRun=$audit->start(); $audit->eraseBatch($thirdRun,'consents'); $audit->finish($thirdRun);
auditCheck((int)$pdo->query("SELECT COUNT(DISTINCT instance_id) FROM destruction_events WHERE subject_ref='consent:154'")->fetchColumn()===3,'three real erasures of same PK have three distinct generations');
// Losing projection state must not silently invent a fresh generation for old history.
$pdo->exec("DELETE FROM destruction_instances WHERE subject_ref='consent:154'");
$pdo->prepare('INSERT INTO personal_data_consents VALUES (?,?,?,?,?)')->execute([154,'project_request',$old,$old,$payload]);
$lostState=$audit->start();
auditError(fn()=>$audit->eraseBatch($lostState,'consents'),'missing instance state with existing history fails closed');
auditCheck($audit->documents($lostState,'TEST','TEST')===null,'lost generation state does not fabricate evidence');
$audit->registerRestoredInstances(bin2hex(random_bytes(16)),'consent',[154]);
$recoveredRun=$audit->start(); $audit->eraseBatch($recoveredRun,'consents'); $audit->finish($recoveredRun);
$before=auditCount($pdo,'destruction_events');
foreach ($markers as $m) {
    $technical=json_encode([$pdo->query('SELECT * FROM destruction_events')->fetchAll(PDO::FETCH_ASSOC),$pdo->query('SELECT * FROM destruction_instances')->fetchAll(PDO::FETCH_ASSOC),$pdo->query('SELECT * FROM destruction_restorations')->fetchAll(PDO::FETCH_ASSOC)],JSON_THROW_ON_ERROR);
    auditCheck(!str_contains($technical,$m) && !str_contains($restoredDocs['act_html'],$m) && !str_contains($restoredDocs['journal_csv'],$m),'generation/history/new documents contain no client marker');
}
auditOrder($pdo,200); $failed=$audit->start();
auditTrigger($pdo,'destruction_events','BEFORE','INSERT','fail_event');
auditError(fn()=>$audit->eraseBatch($failed,'order_contacts'),'event INSERT failure propagated');
$pdo->exec('DROP TRIGGER fail_event');
auditCheck((int)$pdo->query('SELECT COUNT(*) FROM orders WHERE id=200 AND personal_data_erased_at IS NULL')->fetchColumn()===1 && auditCount($pdo,'destruction_events')===$before,'event failure rolls source UPDATE back');
// A database trigger can report a matched UPDATE yet prevent the intended clearing.
$postRun=$audit->start();
$pdo->exec($mysql
    ? 'CREATE TRIGGER prevent_erasure BEFORE UPDATE ON orders FOR EACH ROW SET NEW.phone = OLD.phone'
    : "CREATE TRIGGER prevent_erasure BEFORE UPDATE ON orders BEGIN SELECT RAISE(IGNORE); END");
auditError(fn()=>$audit->eraseBatch($postRun,'order_contacts'),'unchanged field/zero UPDATE rejected by outcome checks');
$pdo->exec('DROP TRIGGER prevent_erasure');
auditCheck(auditCount($pdo,'destruction_events')===$before && $audit->documents($postRun,'TEST','TEST')===null,'no evidence for unfulfilled UPDATE postcondition');
$insert=$pdo->prepare('INSERT INTO analytics_consent_events VALUES (?,?,?,?)');
for($i=1;$i<=503;$i++) $insert->execute([$i,$old,$markers[1],$payload]);
$partial=$audit->start();
auditCheck($audit->eraseBatch($partial,'analytics',500)===500,'500-record batch committed');
auditCheck($audit->eraseBatch($partial,'analytics',1)===1,'next bounded batch committed');
$sql=$mysql ? "CREATE TRIGGER fail_second BEFORE DELETE ON analytics_consent_events FOR EACH ROW BEGIN IF OLD.id=503 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'; END IF; END" : "CREATE TRIGGER fail_second BEFORE DELETE ON analytics_consent_events WHEN OLD.id=503 BEGIN SELECT RAISE(ABORT,'synthetic failure'); END";
$pdo->exec($sql);
auditError(fn()=>$audit->eraseBatch($partial,'analytics',2),'second record failure rolls back current batch');
$pdo->exec('DROP TRIGGER fail_second');
auditCheck(auditCount($pdo,'analytics_consent_events')===2,'both failed-batch records retained');
$pd=$audit->documents($partial,'TEST','TEST');
auditCheck($pd!==null && substr_count($pd['act_html'],'<tr><td>')===501 && !str_contains($pd['journal_csv'],'№502') && !str_contains($pd['journal_csv'],'№503'),'one partial act: 501 committed records, no failed batch');
auditCheck($pdo->query("SELECT status FROM destruction_runs WHERE run_id='$partial'")->fetchColumn()==='partial','caught failure cannot become complete');
$retry=$audit->start();
auditCheck($audit->eraseBatch($retry,'analytics')===2,'retry processes remaining records only');
$audit->finish($retry);
$insert->execute([504,$old,$markers[1],$payload]); $interrupted=$audit->start();
auditCheck($audit->eraseBatch($interrupted,'analytics')===1,'committed batch survives unfinished run');
$restarted=new DestructionAudit($pdo);
auditError(fn()=>$restarted->documents($interrupted,'TEST','TEST'),'interrupted run cannot produce act');
$restarted->finish($interrupted,true);
auditCheck(substr_count($restarted->documents($interrupted,'TEST','TEST')['act_html'],'<tr><td>')===1,'recovery uses durable facts, no re-erasure');
$insert->execute([505,$old,$markers[1],$payload]); $badDelete=$audit->start();
auditTrigger($pdo,'analytics_consent_events','BEFORE','DELETE','fail_delete');
auditError(fn()=>$audit->eraseBatch($badDelete,'analytics'),'source DELETE failure rejected');
$pdo->exec('DROP TRIGGER fail_delete');
auditCheck($audit->documents($badDelete,'TEST','TEST')===null && auditCount($pdo,'analytics_consent_events')===1,'failed source: no act or deletion');
$pdo->prepare('INSERT INTO chat_conversations VALUES (?,?,?,?)')->execute([300,null,$old,$markers[0]]);
$pdo->prepare('INSERT INTO chat_messages VALUES (?,?,?)')->execute([300,300,$payload]); $badChat=$audit->start();
auditTrigger($pdo,'chat_messages','BEFORE','DELETE','fail_child');
auditError(fn()=>$audit->eraseBatch($badChat,'conversations'),'chat child failure rejected');
$pdo->exec('DROP TRIGGER fail_child');
auditCheck(auditCount($pdo,'chat_conversations')===1 && auditCount($pdo,'chat_messages')===1 && $audit->documents($badChat,'TEST','TEST')===null,'chat parent/child retained on error');
$pdo->beginTransaction();
auditError(fn()=>$audit->eraseBatch($run,'analytics'),'caller transaction not silently committed');
auditCheck($pdo->inTransaction(),'caller transaction stays open'); $pdo->rollBack();
$clear=$audit->start(); $audit->eraseBatch($clear,'order_contacts'); $audit->finish($clear);
$pdo->prepare("INSERT INTO orders (id,customer_name,phone,project_comment,status,personal_data_expires_at) VALUES (600,'','','','new',?)")->execute([$old]);
$emptyFields=$audit->start();
auditCheck($audit->eraseBatch($emptyFields,'order_contacts')===1,'retention marker can change on empty source');
$audit->finish($emptyFields);
auditCheck($audit->documents($emptyFields,'TEST','TEST')===null,'no false PD destruction event for already empty fields');
auditCheck(in_array('014_destruction_audit.sql',array_map('basename',glob(__DIR__.'/../migrations/[0-9][0-9][0-9]_*.sql')?:[])),'approved migration present in migration runner');
if($mysql) {
    auditCheck($pdo->query('SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_COLUMN)===['InnoDB'],'all test tables really InnoDB');
    $child=proc_open([PHP_BINARY,__FILE__,'--crash-worker'],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($child)) throw new RuntimeException('Cannot start isolated crash worker');
    $childOut=stream_get_contents($pipes[1]); $childErr=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $childExit=proc_close($child);
    $childResult=json_decode($childOut,true,512,JSON_THROW_ON_ERROR);
    auditCheck($childExit===23 && $childResult['changed']===1 && $childErr==='','separate PHP process exits after real committed batch');
    $crashedRun=$childResult['run'];
    auditError(fn()=>$audit->documents($crashedRun,'TEST','TEST'),'process exit without finish leaves act unavailable');
    $audit->finish($crashedRun,true);
    auditCheck(substr_count($audit->documents($crashedRun,'TEST','TEST')['act_html'],'<tr><td>')===1,'after process exit recovery uses committed event only');
    $insert->execute(['18446744073709551615',$old,$markers[1],$payload]);
    $large=$audit->start();
    auditCheck($audit->eraseBatch($large,'analytics')===1,'full BIGINT UNSIGNED internal primary key supported');
    $audit->finish($large);
    auditCheck(str_contains($audit->documents($large,'TEST','TEST')['journal_csv'],'№18446744073709551615'),'large PK preserved exactly without float/integer truncation');
    // Two independent connections: finalization must not overtake an active batch.
    $other=new PDO('mysql:host=127.0.0.1;port=33383;dbname=destruction_audit_test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $other->exec('SET SESSION innodb_lock_wait_timeout=1');
    $locked=$audit->start();
    $pdo->beginTransaction();
    $hold=$pdo->prepare('SELECT status FROM destruction_runs WHERE run_id=? FOR UPDATE'); $hold->execute([$locked]); $hold->fetchColumn();
    auditError(fn()=>(new DestructionAudit($other))->finish($locked),'finalization cannot overtake batch run-row lock');
    $pdo->rollBack();
    $audit->finish($locked,true);
    auditCheck($audit->documents($locked,'TEST','TEST')===null,'lock failure produces no speculative act');
    $receiptCount=auditCount($pdo,'destruction_restorations');
    $pdo->beginTransaction();
    $hold=$pdo->query('SELECT id FROM personal_data_consents WHERE id=155 FOR UPDATE'); $hold->fetchColumn();
    $blockedRestore=bin2hex(random_bytes(16));
    auditError(fn()=>(new DestructionAudit($other))->registerRestoredInstances($blockedRestore,'consent',[155]),'restoration cannot rotate a source row locked by another operation');
    auditCheck(!$other->inTransaction() && auditCount($other,'destruction_restorations')===$receiptCount,'competing restoration times out without partial marker');
    $pdo->rollBack();
    $other=null;
    $pdo->exec('ALTER TABLE analytics_consent_events ENGINE=MyISAM'); $badEngine=$audit->start();
    auditError(fn()=>$audit->eraseBatch($badEngine,'analytics'),'nontransactional source engine refused');
    $pdo->exec('ALTER TABLE analytics_consent_events ENGINE=InnoDB');
}
require __DIR__.'/destruction-full-restore.php';
if($mysql)require __DIR__.'/destruction-audit-integration.php';
echo ($mysql?'MySQL/InnoDB isolated server':'SQLite :memory:').': ALL CHECKS PASSED. No project DB or real cleanup used.'.PHP_EOL;

