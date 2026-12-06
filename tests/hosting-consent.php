<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Dedicated server only. Never load bd.php or credentials from the working project.
$expected = realpath((string)getenv('VEGA_HOSTING_TEST_DATADIR'));
if (!$expected || !str_contains(str_replace('\\','/',$expected), '/vega-hosting-consent-2026-12-04/mysql-data-')) throw new RuntimeException('Dedicated test directory required');
$pdo = new PDO('mysql:host=127.0.0.1;port=33384;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$actual = $pdo->query('SELECT @@datadir')->fetchColumn();
if (strcasecmp(rtrim(str_replace('\\','/',$actual),'/'),rtrim(str_replace('\\','/',$expected),'/'))!==0) throw new RuntimeException('Wrong server: refusing writes');
$pdo->exec('CREATE DATABASE hosting_consent_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pdo->exec('USE hosting_consent_test'); $pdo->exec("SET time_zone='+00:00'");
$sql = preg_replace('~/\*.*?\*/~s','',file_get_contents(__DIR__.'/../deploy/spaceweb/schema.sql'));
$sql = preg_replace('/^--[^\r\n]*\R?/m','',$sql);
foreach(array_filter(array_map('trim',explode(';',$sql))) as $statement) $pdo->exec($statement);
// Assemble the existing schema only on this fresh, verified isolated server.
$fixture=$expected.'/schema-fixture';mkdir($fixture);mkdir($fixture.'/migrations');
copy(__DIR__.'/../migrate.php',$fixture.'/migrate.php');
foreach(glob(__DIR__.'/../migrations/*.sql') as $file)copy($file,$fixture.'/migrations/'.basename($file));
file_put_contents($fixture.'/bd.php',"<?php $"."pdo=$"."GLOBALS['pdo'];");
require $fixture.'/migrate.php';
require_once __DIR__.'/../services/OrderService.php';
require_once __DIR__.'/../services/OrderLifecycleService.php';
require_once __DIR__.'/../services/PersonalDataService.php';
$checks=0;
function hc(bool $ok,string $label):void {global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo 'PASS: '.$label.PHP_EOL;}
function proof(PDO $p,int $id):array {$q=$p->prepare('SELECT * FROM personal_data_consents WHERE order_id=?');$q->execute([$id]);return $q->fetch()?:[];}
if(!(int)$pdo->query("SELECT COUNT(*) FROM services WHERE id=1")->fetchColumn())$pdo->exec("INSERT INTO services(id,name,slug) VALUES(1,'Synthetic service','synthetic')");
if(!(int)$pdo->query("SELECT COUNT(*) FROM tariffs WHERE id=1")->fetchColumn())$pdo->exec("INSERT INTO tariffs(id,service_id,name,price) VALUES(1,1,'Synthetic tariff',5000)");
foreach([[],['spaceweb_consent'=>'0'],['spaceweb_consent'=>['1']],['personal_data_consent'=>'1']] as $input)hc(!ConsentService::hostingChoice($input),'missing/forged/legacy field cannot grant new consent');
hc(ConsentService::hostingChoice(['spaceweb_consent'=>'1']),'explicit new hosting checkbox accepted');
$e=ConsentService::evidence('website_lead',str_repeat('a',64),'2020-01-01 00:00:00');
hc($e['purpose_code']==='hosting_storage'&&$e['consent_expires_at']===null,'new evidence has separate purpose and goal-based term');
hc($e['retention_until']===ConsentService::ACTIVE_EVIDENCE_RETENTION,'active evidence cannot age out before purpose ends');
hc($e['consent_text']===implode("\n\n",array_column(ConsentService::CONSENT_SECTIONS,1)),'saved evidence exactly matches displayed sections');
hc(!str_contains($e['consent_text'],'????????')&&!str_contains($e['consent_text'],'Предпортовая')&&!str_contains($e['consent_text'],'GPT'),'consent has no unresolved technical placeholders or unrelated details');
$service=new OrderService($pdo);$customer=['name'=>'Synthetic client','phone'=>'+70000000000','comment'=>'SYNTHETIC REQUEST'];
$lead=$service->createLead($customer,1,str_repeat('b',64),$e);$repeat=$service->createLead($customer,1,str_repeat('b',64),$e);
hc($lead['created']&&!$repeat['created']&&$lead['id']===$repeat['id'],'lead idempotency remains');
$order=$pdo->query('SELECT * FROM orders WHERE id='.(int)$lead['id'])->fetch();
hc($order['personal_data_expires_at']===RetentionPolicy::addMonths($order['last_contact_at'],6)&&$order['last_contact_at']>'2020-01-01 00:00:00','six-month request term comes from receipt, not consent timestamp');
$cart=$service->createCartOrder($customer,[1],str_repeat('c',64),ConsentService::evidence('website_cart','cart'));
$cartRepeat=$service->createCartOrder($customer,[1],str_repeat('c',64),ConsentService::evidence('website_cart','cart'));
hc($cart['total']===null&&!$cartRepeat['created']&&$cartRepeat['id']===$cart['id'],'cart remains unpriced and idempotent');
hc((int)$pdo->query("SELECT COUNT(*) FROM personal_data_consents WHERE purpose_code='hosting_storage'")->fetchColumn()===2 && (int)$pdo->query("SELECT COUNT(*) FROM personal_data_consents WHERE purpose_code='project_request'")->fetchColumn()===0,'new submissions do not create fictitious general consent');
$lifecycle=new OrderLifecycleService($pdo);$lifecycle->update($lead['id'],'processing');$p=proof($pdo,$lead['id']);
hc($p['consent_ended_at']===null&&$p['consent_expires_at']===null,'order in work beyond six months retains hosting permission');
$lifecycle->update($lead['id'],'completed');hc(proof($pdo,$lead['id'])['consent_ended_at']===null,'unreviewed completed order does not end hosting permission');
// Add a real historical-purpose fixture; its accepted content/version must remain immutable.
$pdo->exec("INSERT INTO orders(customer_name,phone,status,created_at,last_contact_at,personal_data_expires_at) VALUES('Synthetic','+70000000000','new','2020-01-01','2020-01-01','2099-01-01')");$legacyId=(int)$pdo->lastInsertId();
$old=$e;$old['purpose_code']='project_request';$old['consent_version']='project-request-v8-draft';$old['privacy_policy_version']='2026-11-20-draft-3';$old['consent_text']='HISTORICAL ACCEPTED TEXT';$old['evidence_hash']=hash('sha256','old immutable evidence');$old['consent_expires_at']='2099-01-01 00:00:00';$old['retention_until']='2099-01-01 00:00:00';
ConsentService::record($pdo,$legacyId,$old);$lifecycle->update($legacyId,'processing');$p=proof($pdo,$legacyId);
hc($p['consent_ended_at']!==null&&$p['retention_until']===RetentionPolicy::addMonths($p['consent_ended_at'],36),'legacy request consent still ends on contract transition');
foreach(['consent_text','consent_version','privacy_policy_version','evidence_hash','accepted_at'] as $field)hc($p[$field]===$old[$field],'historical '.$field.' unchanged');
$pdo->exec("INSERT INTO orders(customer_name,phone,status,created_at,last_contact_at,personal_data_expires_at) VALUES('Synthetic','+70000000000','new','2020-01-01','2020-01-01','2099-01-01')");$v1=(int)$pdo->lastInsertId();$v1proof=$old;$v1proof['consent_version']='project-request-v1';$v1proof['consent_expires_at']='2098-01-01 00:00:00';ConsentService::record($pdo,$v1,$v1proof);$lifecycle->update($v1,'discussion',gmdate('Y-m-d H:i:s'));
hc(proof($pdo,$v1)['consent_expires_at']===$v1proof['consent_expires_at'],'v1 historical permission cap unchanged');
// Projection and actual sync must agree for withdrawal / actual erasure.
$pdo->exec("UPDATE personal_data_consents SET withdrawn_at='2025-01-01 00:00:00' WHERE order_id=".(int)$cart['id']);
$now=$pdo->quote($pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn());
$preview=$pdo->query(ConsentService::previewSyncCte($now).' SELECT id,consent_ended_at,retention_until FROM audit_consents ORDER BY id')->fetchAll();
ConsentService::sync($pdo);$actual=$pdo->query('SELECT id,consent_ended_at,retention_until FROM personal_data_consents ORDER BY id')->fetchAll();hc($preview===$actual,'SELECT-only consent projection matches real sync');
$p=proof($pdo,$cart['id']);hc($p['consent_ended_at']==='2025-01-01 00:00:00'&&$p['retention_until']==='2028-01-01 00:00:00','withdrawal starts three-year evidence term');
ConsentService::sync($pdo);hc(proof($pdo,$cart['id'])===$p,'repeat sync cannot renew ended hosting permission');
// Closed enquiry retains the existing no-more-than-30-day source limit.
$closed=$service->createLead($customer,1,str_repeat('d',64),ConsentService::evidence('website_lead','closed'));$lifecycle->update($closed['id'],'closed');
hc(proof($pdo,$closed['id'])['consent_ended_at']===null,'closure alone does not invent a confirmed erasure');
$c=$pdo->query('SELECT personal_data_expires_at,closed_at FROM orders WHERE id='.(int)$closed['id'])->fetch();hc(strtotime($c['personal_data_expires_at'].' UTC')<=strtotime($c['closed_at'].' UTC')+30*86400,'closed-enquiry limit preserved');
// Reviewed archive: only the existing 3-year deadline makes contacts eligible.
$pdo->exec("UPDATE orders SET created_at='2020-01-01' WHERE id=".(int)$lead['id']);$lifecycle->confirmArchive($lead['id'],'2020-02-01 00:00:00',true);
$before=PersonalDataService::previewExpired($pdo);$a=new DestructionAudit($pdo);$run=$a->start();$result=PersonalDataService::eraseExpired($pdo,$a,$run);$a->finish($run);
hc($result['orders']===$before['orders']&&$result['consent_evidence']===$before['consent_evidence'],'audited cleanup agrees with dry-run eligibility');
$p=proof($pdo,$lead['id']);$erased=$pdo->query('SELECT personal_data_erased_at FROM orders WHERE id='.(int)$lead['id'])->fetchColumn();
hc($erased!==null&&$p['consent_ended_at']===$erased&&$p['retention_until']===RetentionPolicy::addMonths($erased,36),'hosting ends only after committed archive erasure; proof survives three more years');
$events=(int)$pdo->query('SELECT COUNT(*) FROM destruction_events')->fetchColumn();$docs=$a->documents($run,'TEST OPERATOR','TEST ADDRESS');
$second=PersonalDataService::eraseExpired($pdo);hc(array_sum($second)===0&&(int)$pdo->query('SELECT COUNT(*) FROM destruction_events')->fetchColumn()===$events,'repeat cleanup creates no duplicate events');
hc($a->documents($run,'TEST OPERATOR','TEST ADDRESS')===$docs,'regenerating act changes no erasure');
// Proof erasure remains bounded to known purposes and retains active/unknown records.
$pdo->exec("UPDATE personal_data_consents SET consent_ended_at='2020-01-01',retention_until='2020-01-01' WHERE order_id=".(int)$lead['id']);
$other=$e;$other['purpose_code']='future_purpose';$other['retention_until']='2020-01-01 00:00:00';ConsentService::record($pdo,$closed['id'],$other);$pdo->exec("UPDATE personal_data_consents SET consent_ended_at='2020-01-01' WHERE purpose_code='future_purpose'");
$auditRun=$a->start();hc($a->eraseBatch($auditRun,'consents')===1,'ended expired hosting proof is actually audited and erased');$a->finish($auditRun);hc((int)$pdo->query("SELECT COUNT(*) FROM personal_data_consents WHERE purpose_code='future_purpose'")->fetchColumn()===1,'unknown purposes remain outside cleanup');
// An erasure error must not end a still-active hosting permission.
$failure=$service->createLead($customer,1,str_repeat('e',64),ConsentService::evidence('website_lead','failure'));
$pdo->exec("UPDATE orders SET personal_data_expires_at='2020-01-01' WHERE id=".(int)$failure['id']);
$pdo->exec("CREATE TRIGGER fail_hosting_erasure BEFORE UPDATE ON orders FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'");
try{PersonalDataService::eraseExpired($pdo);throw new LogicException('Expected failure');}catch(PDOException){}finally{$pdo->exec('DROP TRIGGER fail_hosting_erasure');}
hc(proof($pdo,$failure['id'])['consent_ended_at']===null&&$pdo->query('SELECT personal_data_erased_at FROM orders WHERE id='.(int)$failure['id'])->fetchColumn()===null,'failed erasure rolls back and never ends hosting permission');
// Leave only synthetic fixtures available to the isolated HTTP rejection checks.
echo 'All '.$checks.' checks passed on dedicated MySQL/InnoDB; working database never connected.'.PHP_EOL;
