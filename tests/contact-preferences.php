<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../services/OrderService.php';

// SQLite memory only: never load bd.php, send notifications, or create real orders.
$checks = 0;
function contactCheck(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException($label);
    $checks++;
}
$base = ['customer_name' => 'Synthetic visitor', 'customer_phone' => '+70000000000', 'project_comment' => 'Synthetic enquiry'];
[$errors, $customer] = OrderService::validateCustomer($base);
contactCheck($errors === [] && $customer['contactMethod'] === 'phone' && $customer['telegramUsername'] === null, 'Existing forms default to phone');
foreach (['phone', 'max', 'telegram'] as $method) {
    [$errors, $result] = OrderService::validateCustomer($base + ['contact_method' => $method, 'telegram_username' => '@Synthetic_User']);
    contactCheck($errors === [] && $result['contactMethod'] === $method, 'Allowed method: ' . $method);
    contactCheck($result['telegramUsername'] === ($method === 'telegram' ? 'Synthetic_User' : null), 'Only Telegram retains username');
}
foreach (['', '@', '123456789', '@@Test_User', '<script>', 'тестовый_ник', str_repeat('a', 33), ['Synthetic_User']] as $invalid) {
    [$errors] = OrderService::validateCustomer($base + ['contact_method' => 'telegram', 'telegram_username' => $invalid]);
    contactCheck($errors !== [], 'Reject invalid username');
}
foreach (['email', ['telegram']] as $invalid) {
    [$errors] = OrderService::validateCustomer($base + ['contact_method' => $invalid]);
    contactCheck($errors !== [], 'Reject invalid method');
}
[$errors] = OrderService::validateCustomer(array_replace($base, ['customer_phone' => '', 'contact_method' => 'telegram', 'telegram_username' => '@Synthetic_User']));
contactCheck($errors !== [], 'Phone remains required for Telegram');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, customer_name TEXT, phone TEXT, contact_method TEXT, telegram_username TEXT, project_comment TEXT, total INTEGER, status TEXT, source TEXT, request_token TEXT UNIQUE, personal_data_expires_at TEXT, last_contact_at TEXT);
CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INTEGER, tariff_id INTEGER, service_name TEXT, tariff_name TEXT, price INTEGER);
CREATE TABLE personal_data_consents (id INTEGER PRIMARY KEY, order_id INTEGER, purpose_code TEXT, consent_version TEXT, privacy_policy_version TEXT, consent_text TEXT, source TEXT, accepted_at TEXT, evidence_hash TEXT, retention_until TEXT, consent_expires_at TEXT, subject_hash TEXT)');
$service = new OrderService($pdo);
foreach (['telegram', 'max', 'phone'] as $method) {
    [$errors, $customer] = OrderService::validateCustomer($base + ['contact_method' => $method, 'telegram_username' => '@Synthetic_User']);
    $token = hash('sha256', 'synthetic-' . $method);
    $proof = ConsentService::evidence('website_lead', $token);
    $result = $service->createLead($customer, null, $token, $proof);
    $row = $pdo->query('SELECT * FROM orders WHERE id=' . $result['id'])->fetch();
    contactCheck($result['created'] && $row['contact_method'] === $method && $row['phone'] === $base['customer_phone'], 'Persist selected method and reserve phone');
    contactCheck($row['telegram_username'] === ($method === 'telegram' ? 'Synthetic_User' : null), 'Persist normalized username without numeric-ID conversion');
    contactCheck($row['personal_data_expires_at'] === RetentionPolicy::addMonths($row['last_contact_at'], RetentionPolicy::LEAD_MONTHS), 'Existing retention unchanged');
    $repeat = $service->createLead(array_replace($customer, ['contactMethod' => 'phone']), null, $token, $proof);
    contactCheck(!$repeat['created'] && $repeat['id'] === $result['id'], 'Request token remains idempotent');
    contactCheck($pdo->query('SELECT contact_method FROM orders WHERE id=' . $result['id'])->fetchColumn() === $method, 'Replay does not overwrite preference');
}
contactCheck((int)$pdo->query('SELECT COUNT(*) FROM personal_data_consents')->fetchColumn() === 3, 'One hosting-consent proof per actual new order');
$pdo->exec("CREATE TRIGGER fail_proof BEFORE INSERT ON personal_data_consents BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
try {
    $token = hash('sha256', 'synthetic-rollback');
    $service->createLead($customer, null, $token, ConsentService::evidence('website_lead', $token));
    throw new RuntimeException('Expected rollback');
} catch (PDOException) {
    contactCheck((int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn() === 3 && !$pdo->inTransaction(), 'Failed proof rolls the entire order back');
}
echo "PASS: $checks contact-preference checks; SQLite memory only, no real orders or messages." . PHP_EOL;
