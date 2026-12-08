<?php

declare(strict_types=1);

/** Verified SQL erasure and immutable evidence. HTTP views use documents() only. */
final class DestructionAudit
{
    private const CATEGORIES = [
        'request_contacts' => 'Контактные данные заявки',
        'request_description' => 'Описание задачи и пожелания',
        'consultation' => 'Консультационная переписка и сведения чата',
        'consent_evidence' => 'Подтверждение согласия',
        'analytics_consent' => 'Сведения о выборе аналитики',
    ];
    private const SYSTEMS = ['mysql' => 'Vega Studio — основная MySQL сайта'];
    private const METHODS = ['delete' => 'Удаление записи', 'clear_fields' => 'Очистка указанных полей'];
    private const REASONS = ['retention_expired' => 'Истечение срока хранения', 'withdrawal' => 'Отзыв согласия при отсутствии иного основания', 'purpose_achieved' => 'Достижение цели обработки'];
    private const SOURCES = ['order' => 'Заявка', 'conversation' => 'Чат', 'consent' => 'Согласие', 'analytics' => 'Запись выбора аналитики'];
    private const SOURCE_TABLES = ['order' => 'orders', 'conversation' => 'chat_conversations', 'consent' => 'personal_data_consents', 'analytics' => 'analytics_consent_events'];

    public function __construct(private PDO $pdo)
    {
        if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('Audit requires PDO exceptions');
        }
    }

    public function start(): string
    {
        $this->outsideTransaction();
        $this->transactionalTables(['destruction_runs', 'destruction_events', 'destruction_instances', 'destruction_restorations']);
        $id = bin2hex(random_bytes(16));
        $this->pdo->prepare('INSERT INTO destruction_runs (run_id, started_at, status) VALUES (?, ?, ?)')
            ->execute([$id, gmdate('Y-m-d H:i:s'), 'running']);
        return $id;
    }

    /**
     * Separate post-restore step, NOT called by ordinary cleanup. The trusted
     * restore coordinator provides one persisted random restoration ID and IDs
     * actually restored. Pause cleanup until ALL restored rows are registered.
     * This does not inspect a backup or certify how a source row reappeared.
     */
    public function registerRestoredInstances(string $restorationId, string $source, array $ids): int
    {
        $this->outsideTransaction();
        $this->id($restorationId);
        if (!isset(self::SOURCE_TABLES[$source]) || count($ids) < 1 || count($ids) > 500) {
            throw new InvalidArgumentException('Invalid restoration batch');
        }
        $normalized = [];
        foreach ($ids as $id) {
            if (!is_int($id) && !is_string($id)) throw new InvalidArgumentException('Invalid restored primary key');
            $id = (string)$id;
            $this->sourceId($id);
            $normalized[$id] = $id;
        }
        $ids = array_values($normalized);
        usort($ids, static fn(string $a, string $b): int => strlen($a) <=> strlen($b) ?: strcmp($a, $b));
        $table = self::SOURCE_TABLES[$source];
        $this->transactionalTables([$table, 'destruction_instances', 'destruction_restorations']);
        $this->pdo->beginTransaction();
        try {
            $changed = 0;
            foreach ($ids as $id) {
                // Same lock order as erasure: actual source row, then generation.
                $row = $this->pdo->prepare("SELECT id FROM $table WHERE id = ?" . $this->lockSuffix());
                $row->execute([$id]);
                $actualId = $row->fetchColumn();
                if ($actualId === false || (string)$actualId !== $id) throw new LogicException('Restored source record does not exist');
                $reference = $source . ':' . $actualId;
                $current = $this->pdo->prepare('SELECT instance_id FROM destruction_instances WHERE subject_ref = ?' . $this->lockSuffix());
                $current->execute([$reference]);
                $previous = $current->fetchColumn();
                $receipt = $this->pdo->prepare('SELECT instance_id FROM destruction_restorations WHERE restoration_id = ? AND subject_ref = ?');
                $receipt->execute([$restorationId, $reference]);
                $registered = $receipt->fetchColumn();
                if ($registered !== false) {
                    if ($previous !== $registered) throw new LogicException('Restoration token superseded; refusing to rewind generation');
                    continue;
                }
                $next = bin2hex(random_bytes(16));
                if ($previous === false) {
                    $this->pdo->prepare('INSERT INTO destruction_instances (subject_ref, instance_id) VALUES (?, ?)')->execute([$reference, $next]);
                } else {
                    $this->pdo->prepare('UPDATE destruction_instances SET instance_id = ? WHERE subject_ref = ?')->execute([$next, $reference]);
                }
                $this->pdo->prepare('INSERT INTO destruction_restorations (restoration_id, subject_ref, previous_instance_id, instance_id, registered_at) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$restorationId, $reference, $previous === false ? null : $previous, $next, gmdate('Y-m-d H:i:s')]);
                $changed++;
            }
            $this->pdo->commit();
            return $changed;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /**
     * Standalone, NOT wired to maintenance. No caller-supplied ID, SQL, proof flag
     * or callback: references come only from actual selected source primary keys.
     * Eligibility mirrors current retention paths; ConsentService::sync remains
     * the future coordinator's responsibility, before selecting expired consents.
     */
    public function eraseBatch(string $runId, string $operation, int $limit = 500): int
    {
        $this->outsideTransaction();
        $this->id($runId);
        if ($limit < 1 || $limit > 500) throw new InvalidArgumentException('Invalid batch limit');
        $now = $this->dbNow();
        $definitions = $this->definitions($now);
        if (!isset($definitions[$operation])) throw new InvalidArgumentException('Unsupported destruction operation');
        [$table, $source, $where] = $definitions[$operation];
        $chatChildren = ['telegram_assignments', 'chat_admin_reads', 'chat_admin_presence', 'chat_assistant_state', 'chat_messages'];
        $tables = ['destruction_runs', 'destruction_events', 'destruction_instances', $table];
        if ($operation === 'conversations') $tables = array_merge($tables, $chatChildren, ['orders', 'telegram_sessions']);
        $this->transactionalTables($tables);
        $this->pdo->beginTransaction();
        try {
            $this->lockRun($runId);
            return $this->eraseSelected($runId,$operation,$limit,$now,$table,$source,$where,$chatChildren);
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            try { $this->finish($runId, true); } catch (Throwable) { }
            throw $error;
        }
    }

    private function dbNow(): string
    {
        $utc = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? (string)$this->pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn()
            : gmdate('Y-m-d H:i:s');
        return $this->pdo->quote($utc);
    }

    private function definitions(string $now): array
    {
        $completedExpiry = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'DATE_ADD(obligations_completed_at, INTERVAL 3 YEAR)'
            : "datetime(obligations_completed_at, '+3 years')";
        return [
            'order_contacts' => ['orders', 'order', "personal_data_erased_at IS NULL AND ((status IN ('new','discussion','closed') AND personal_data_expires_at <= $now) OR (status = 'completed' AND proof_saved_at IS NOT NULL AND obligations_completed_at IS NOT NULL AND $completedExpiry <= $now))"],
            'archive_comments' => ['orders', 'order', "status = 'completed' AND proof_saved_at IS NOT NULL AND obligations_completed_at IS NOT NULL AND personal_data_erased_at IS NULL AND project_comment IS NOT NULL"],
            'consents' => ['personal_data_consents', 'consent', "purpose_code IN ('project_request', 'hosting_storage') AND consent_ended_at IS NOT NULL AND retention_until <= $now"],
            'analytics' => ['analytics_consent_events', 'analytics', "retention_until <= $now"],
            'conversations' => ['chat_conversations', 'conversation', "personal_data_expires_at <= $now AND (linked_order_id IS NULL OR NOT EXISTS (SELECT 1 FROM orders o WHERE o.id = linked_order_id) OR EXISTS (SELECT 1 FROM orders o WHERE o.id = linked_order_id AND (o.status IN ('new','discussion','closed') OR (o.status = 'completed' AND o.proof_saved_at IS NOT NULL AND o.obligations_completed_at IS NOT NULL))))"],
        ];
    }

    private function eraseSelected(string $runId,string $operation,int $limit,string $now,string $table,string $source,string $where,array $chatChildren): int
    {
            // Scan candidates without locking ranges of unrelated records.
            // Recheck each candidate through its exact primary key with a current
            // locking read before changing it. No client field contents are read.
            $flags = $table === 'orders'
                ? ", CASE WHEN customer_name <> '' OR phone <> '' OR COALESCE(telegram_username, '') <> '' THEN 1 ELSE 0 END AS has_contacts, CASE WHEN project_comment IS NOT NULL AND project_comment <> '' THEN 1 ELSE 0 END AS has_comment"
                : '';
            $query = $this->pdo->query("SELECT id FROM $table WHERE $where ORDER BY id LIMIT $limit");
            $records = $query->fetchAll(PDO::FETCH_ASSOC);
            $changed = 0;
            foreach ($records as $record) {
                $id = (string)$record['id'];
                $this->sourceId($id);
                $current = $this->pdo->prepare("SELECT id$flags FROM $table WHERE id = ? AND $where" . $this->lockSuffix());
                $current->execute([$id]);
                $record = $current->fetch(PDO::FETCH_ASSOC);
                if (!$record) continue; // Already erased or no longer eligible.
                $reference = $source . ':' . $id;
                $instance = $this->instanceForErasure($reference);
                $categories = [];
                $method = 'delete';
                if ($operation === 'order_contacts') {
                    $statement = $this->pdo->prepare("UPDATE orders SET customer_name = 'Удалено по истечении срока хранения', phone = '', project_comment = NULL, contact_method = NULL, telegram_username = NULL, personal_data_erased_at = $now WHERE id = ? AND personal_data_erased_at IS NULL");
                    if ((int)$record['has_contacts']) $categories[] = 'request_contacts';
                    if ((int)$record['has_comment']) $categories[] = 'request_description';
                    $postcondition = "SELECT COUNT(*) FROM orders WHERE id = ? AND phone = '' AND customer_name = 'Удалено по истечении срока хранения' AND project_comment IS NULL AND contact_method IS NULL AND telegram_username IS NULL AND personal_data_erased_at IS NOT NULL";
                    $expected = 1;
                    $method = 'clear_fields';
                } elseif ($operation === 'archive_comments') {
                    $statement = $this->pdo->prepare('UPDATE orders SET project_comment = NULL WHERE id = ? AND project_comment IS NOT NULL');
                    if ((int)$record['has_comment']) $categories[] = 'request_description';
                    $postcondition = 'SELECT COUNT(*) FROM orders WHERE id = ? AND project_comment IS NULL';
                    $expected = 1;
                    $method = 'clear_fields';
                } else {
                    if ($operation === 'conversations') {
                        // Keep original local routing cleanup, no Telegram API or profiles.
                        // Lock the linked order to keep its status/expiry decision stable.
                        $parent = $this->pdo->prepare("SELECT id, CASE WHEN status IN ('new','discussion','closed') OR (status = 'completed' AND proof_saved_at IS NOT NULL AND obligations_completed_at IS NOT NULL) THEN 1 ELSE 0 END AS allow_erase FROM orders WHERE id = (SELECT linked_order_id FROM chat_conversations WHERE id = ?)" . $this->lockSuffix());
                        $parent->execute([$id]);
                        $linkedOrder = $parent->fetch(PDO::FETCH_ASSOC);
                        if ($linkedOrder && !(int)$linkedOrder['allow_erase']) continue;
                        $this->pdo->prepare('UPDATE telegram_sessions SET conversation_id = NULL WHERE conversation_id = ?')->execute([$id]);
                        foreach ($chatChildren as $child) {
                            $this->pdo->prepare("DELETE FROM $child WHERE conversation_id = ?")->execute([$id]);
                            $remaining = $this->pdo->prepare("SELECT COUNT(*) FROM $child WHERE conversation_id = ?");
                            $remaining->execute([$id]);
                            if ((int)$remaining->fetchColumn() !== 0) throw new RuntimeException('Chat erasure postcondition failed');
                        }
                    }
                    $statement = $this->pdo->prepare("DELETE FROM $table WHERE id = ?");
                    $categories[] = match ($operation) { 'consents' => 'consent_evidence', 'analytics' => 'analytics_consent', 'conversations' => 'consultation' };
                    $postcondition = "SELECT COUNT(*) FROM $table WHERE id = ?";
                    $expected = 0;
                }
                $statement->execute([$id]);
                if ($statement->rowCount() !== 1) throw new RuntimeException('Erasure did not change selected record');
                $check = $this->pdo->prepare($postcondition);
                $check->execute([$id]);
                if ((int)$check->fetchColumn() !== $expected) throw new RuntimeException('Erasure postcondition failed');
                foreach ($categories as $category) {
                    $this->record($runId, $reference, $instance, $category, $method, $operation === 'archive_comments' ? 'purpose_achieved' : 'retention_expired');
                }
                $changed++;
            }
            $this->pdo->commit();
            return $changed;
    }

    /** No writes, generation allocation or consent synchronization. IDs only. */
    public function previewExpired(int $sampleLimit = 100): array
    {
        if ($sampleLimit < 1 || $sampleLimit > 500) throw new InvalidArgumentException('Invalid preview limit');
        $now = $this->dbNow();
        $definitions = $this->definitions($now);
        $prefix = '';
        $predictSync = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($predictSync) {
            require_once __DIR__.'/ConsentService.php';
            $prefix = ConsentService::previewSyncCte($now);
        }
        $result = ['read_only'=>true,'consent_sync_projected'=>$predictSync,'phases'=>[]];
        foreach ($definitions as $operation=>[$table,$source,$where]) {
            $from = $predictSync ? match ($table) {'orders'=>'audit_orders','personal_data_consents'=>'audit_consents',default=>$table} : $table;
            // Actual run clears full expired orders before considering archive comments.
            if ($operation === 'archive_comments') $where .= ' AND NOT ('.$definitions['order_contacts'][2].')';
            $eventSum = match ($operation) {
                'order_contacts'=>"(CASE WHEN customer_name <> '' OR phone <> '' OR COALESCE(telegram_username, '') <> '' THEN 1 ELSE 0 END + CASE WHEN project_comment IS NOT NULL AND project_comment <> '' THEN 1 ELSE 0 END)",
                'archive_comments'=>"CASE WHEN project_comment <> '' THEN 1 ELSE 0 END",
                default=>'1',
            };
            $totals = $this->pdo->query($prefix."SELECT COUNT(*) AS candidates, COALESCE(SUM($eventSum),0) AS events FROM $from WHERE $where")->fetch(PDO::FETCH_ASSOC);
            $flags = $table === 'orders' ? ", CASE WHEN customer_name <> '' OR phone <> '' OR COALESCE(telegram_username, '') <> '' THEN 1 ELSE 0 END AS has_contacts, CASE WHEN project_comment IS NOT NULL AND project_comment <> '' THEN 1 ELSE 0 END AS has_comment" : '';
            $records = $this->pdo->query($prefix."SELECT id$flags FROM $from WHERE $where ORDER BY id LIMIT $sampleLimit")->fetchAll(PDO::FETCH_ASSOC);
            $samples = [];
            foreach ($records as $record) {
                $categories = match ($operation) {
                    'order_contacts'=>array_values(array_filter([(int)$record['has_contacts']?'request_contacts':null,(int)$record['has_comment']?'request_description':null])),
                    'archive_comments'=>(int)$record['has_comment']?['request_description']:[],
                    'consents'=>['consent_evidence'],'conversations'=>['consultation'],'analytics'=>['analytics_consent'],
                };
                $reference=$source.':'.$record['id'];
                $instance=$this->pdo->prepare('SELECT instance_id FROM destruction_instances WHERE subject_ref=?');$instance->execute([$reference]);$generation=$instance->fetchColumn();
                $warnings=[];
                if ($generation===false) {
                    $q=$this->pdo->prepare('SELECT 1 FROM destruction_events WHERE subject_ref=? LIMIT 1');$q->execute([$reference]);
                    if($q->fetchColumn()!==false)$warnings[]='missing_generation_requires_restoration_registration';
                } else foreach($categories as $category) {
                    $q=$this->pdo->prepare('SELECT 1 FROM destruction_events WHERE subject_ref=? AND instance_id=? AND category_code=? AND method_code=? LIMIT 1');
                    $q->execute([$reference,$generation,$category,$table==='orders'?'clear_fields':'delete']);
                    if($q->fetchColumn()!==false)$warnings[]='duplicate_requires_restoration_registration';
                }
                $samples[]=['reference'=>$reference,'categories'=>$categories,'method'=>$table==='orders'?'clear_fields':'delete','reason'=>$operation==='archive_comments'?'purpose_achieved':'retention_expired','warnings'=>array_values(array_unique($warnings))];
            }
            $result['phases'][$operation]=['candidate_records'=>(int)$totals['candidates'],'potential_events'=>(int)$totals['events'],'sample'=>$samples,'truncated'=>(int)$totals['candidates']>count($samples)];
        }
        return $result;
    }

    /** No public API for asserting success: called only by verified erasure above. */
    private function record(string $runId, string $subjectRef, string $instance, string $category, string $method, string $reason): void
    {
        // One operation per actual record generation, across ALL cleanup runs.
        $this->pdo->prepare('INSERT INTO destruction_events (event_id, run_id, subject_ref, instance_id, category_code, system_code, method_code, reason_code, destroyed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([bin2hex(random_bytes(16)), $runId, $subjectRef, $instance, $category, 'mysql', $method, $reason, gmdate('Y-m-d H:i:s')]);
    }

    private function instanceForErasure(string $reference): string
    {
        $current = $this->pdo->prepare('SELECT instance_id FROM destruction_instances WHERE subject_ref = ?' . $this->lockSuffix());
        $current->execute([$reference]);
        $instance = $current->fetchColumn();
        if ($instance === false) {
            $history = $this->pdo->prepare('SELECT 1 FROM destruction_events WHERE subject_ref = ? LIMIT 1');
            $history->execute([$reference]);
            if ($history->fetchColumn() !== false) throw new LogicException('Missing generation state; explicit restoration registration required');
            $instance = bin2hex(random_bytes(16));
            $this->pdo->prepare('INSERT INTO destruction_instances (subject_ref, instance_id) VALUES (?, ?)')->execute([$reference, $instance]);
        }
        if (!is_string($instance) || !preg_match('/^[a-f0-9]{32}$/D', $instance)) throw new UnexpectedValueException('Invalid record generation');
        return $instance;
    }

    private function lockSuffix(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }

    private function lockRun(string $runId): void
    {
        $check = $this->pdo->prepare('SELECT status FROM destruction_runs WHERE run_id = ?' . $this->lockSuffix());
        $check->execute([$runId]);
        if ($check->fetchColumn() !== 'running') throw new LogicException('Run is not open');
    }

    private function transactionalTables(array $tables): void
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') return; // Isolated unit tests only.
        if ($driver !== 'mysql') throw new LogicException('Unsupported database driver');
        $check = $this->pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        foreach (array_unique($tables) as $table) {
            $check->execute([$table]);
            if (strcasecmp((string)$check->fetchColumn(), 'InnoDB') !== 0) throw new LogicException('Audit requires existing InnoDB tables');
        }
    }

    /** Failed stages must roll back before finishing; earlier committed events remain. */
    public function finish(string $runId, bool $hadErrors = false): void
    {
        $this->outsideTransaction();
        $this->id($runId);
        $update = $this->pdo->prepare('UPDATE destruction_runs SET status = ?, finished_at = ? WHERE run_id = ? AND status = ?');
        $update->execute([$hadErrors ? 'partial' : 'complete', gmdate('Y-m-d H:i:s'), $runId, 'running']);
        if ($update->rowCount() !== 1) throw new LogicException('Run cannot be finished');
    }

    /** One immutable snapshot feeds BOTH the act and corresponding journal export. */
    public function documents(string $runId, string $operatorName, string $operatorAddress): ?array
    {
        $this->outsideTransaction();
        $this->id($runId);
        if (trim($operatorName) === '' || trim($operatorAddress) === '') throw new InvalidArgumentException('Operator details are required');
        $query = $this->pdo->prepare('SELECT * FROM destruction_runs WHERE run_id = ?');
        $query->execute([$runId]);
        $run = $query->fetch(PDO::FETCH_ASSOC);
        if (!$run || !in_array($run['status'], ['complete', 'partial'], true)) throw new LogicException('Only finished runs can produce documents');
        $query = $this->pdo->prepare('SELECT * FROM destruction_events WHERE run_id = ? ORDER BY destroyed_at, event_id');
        $query->execute([$runId]);
        $events = $query->fetchAll(PDO::FETCH_ASSOC);
        if ($events === []) return null; // No empty or speculative destruction acts.
        $escape = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) throw new RuntimeException('Cannot prepare export');
        $rows = '';
        $headers = ['Запуск', 'Событие', 'Тип и номер обращения/записи', 'Поколение записи', 'Категории данных', 'Информационная система', 'Способ', 'Причина', 'Дата уничтожения (UTC)'];
        try {
            fputcsv($stream, $headers, ';', '"', '');
            foreach ($events as $event) {
                $reference = explode(':', $event['subject_ref'], 2);
                if (count($reference) !== 2 || !isset(self::SOURCES[$reference[0]]) || !preg_match('/^[1-9][0-9]{0,19}$/D', $reference[1])
                    || !isset(self::CATEGORIES[$event['category_code']], self::SYSTEMS[$event['system_code']], self::METHODS[$event['method_code']], self::REASONS[$event['reason_code']])
                    || !preg_match('/^[a-f0-9]{32}$/D', $event['event_id'])
                    || !preg_match('/^[a-f0-9]{32}$/D', $event['instance_id'])
                    || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $event['destroyed_at'])) {
                    throw new UnexpectedValueException('Invalid stored record reference');
                }
                $label = self::SOURCES[$reference[0]] . ' №' . $reference[1];
                $cells = [$runId, $event['event_id'], $label, $event['instance_id'], self::CATEGORIES[$event['category_code']], self::SYSTEMS[$event['system_code']], self::METHODS[$event['method_code']], self::REASONS[$event['reason_code']], $event['destroyed_at']];
                fputcsv($stream, $cells, ';', '"', '');
                $rows .= '<tr><td>' . implode('</td><td>', array_map($escape, $cells)) . '</td></tr>';
            }
            rewind($stream);
            $csv = stream_get_contents($stream);
            if ($csv === false) throw new RuntimeException('Cannot read export');
        } finally { fclose($stream); }
        $note = $run['status'] === 'partial' ? 'Запуск завершён с ошибками. Ниже включены только подтверждённые операции, зафиксированные успешно завершёнными транзакциями.' : 'Запуск завершён.';
        $html = '<!doctype html><html lang="ru"><meta charset="utf-8"><title>Акт уничтожения — ' . $runId . '</title>'
            . '<style>body{font:12pt sans-serif}table{border-collapse:collapse;width:100%;font-size:9pt}td,th{border:1px solid #777;padding:5px;overflow-wrap:anywhere}tr{break-inside:avoid}@media print{@page{size:A4 landscape;margin:12mm}}</style>'
            . '<h1>Акт уничтожения персональных данных</h1><p>№ ' . $runId . '. Сформирован по завершении запуска: ' . $escape($run['finished_at']) . ' UTC.</p>'
            . '<p>Оператор: ' . $escape($operatorName) . '. Адрес: ' . $escape($operatorAddress) . '.</p>'
            . '<p>Уничтожение выполнено автоматизированными средствами сайта под ответственностью оператора. ' . $note . '</p>'
            . '<p>Акт подтверждает только перечисленные операции в основной MySQL сайта и только указанные категории данных. Он не подтверждает уничтожение остальных сведений о том же лице, данных в почте, MAX, локальных файлах или резервных копиях SpaceWeb. Перечисленные операции выполняются программой сайта. Носители на бумаге не уничтожались.</p>'
            . '<p>Обращения обозначены типом и внутренним номером записи сайта. Имена, телефоны и содержимое обращений в журнал не включены. Несколько записей могут относиться к одному человеку; число записей не означает число уникальных физических лиц.</p>'
            . '<table><thead><tr><th>' . implode('</th><th>', array_map($escape, $headers)) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<p>Соответствующая выгрузка: ' . $runId . '-journal.csv. SHA-256: ' . hash('sha256', $csv) . '.</p>'
            . '<p>Ответственное лицо, организовавшее автоматическое уничтожение: ' . $escape($operatorName) . ', оператор персональных данных.</p>'
            . '<p>Подпись: ____________________ Дата подписания: ____________________</p>'
            . '<p>Бумажный оригинал акта подписывается собственноручно после формирования. Акт и соответствующая выгрузка хранятся 3 года с даты уничтожения.</p></html>';
        return ['act_html' => $html, 'journal_csv' => $csv, 'run_id' => $runId];
    }

    private function outsideTransaction(): void
    {
        if ($this->pdo->inTransaction()) throw new LogicException('Commit or roll back deletion before this operation');
    }

    private function id(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new InvalidArgumentException('Invalid run identifier');
    }

    private function sourceId(string $id): void
    {
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $id) || (strlen($id) === 20 && strcmp($id, '18446744073709551615') > 0)) {
            throw new InvalidArgumentException('Invalid source primary key');
        }
    }
}
