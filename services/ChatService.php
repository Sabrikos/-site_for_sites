<?php

declare(strict_types=1);

require_once __DIR__ . '/../app.php';
require_once __DIR__ . '/ConsentService.php';

function assistantLimit(PDO $pdo, string $scope, int $maximum, int $seconds): bool
{
    $window = intdiv(time(), $seconds);
    $bucket = hash('sha256', $scope . ':' . $window);
    $pdo->prepare('INSERT IGNORE INTO assistant_limits (bucket, expires_at) VALUES (?, ?)')
        ->execute([$bucket, date('Y-m-d H:i:s', ($window + 1) * $seconds)]);
    $statement = $pdo->prepare('UPDATE assistant_limits SET hits = hits + 1 WHERE bucket = ? AND hits < ?');
    $statement->execute([$bucket, $maximum]);
    return $statement->rowCount() === 1;
}

function assistantInt(string $key, int $default, int $minimum, int $maximum): int
{
    return max($minimum, min($maximum, (int) appEnv($key, (string) $default)));
}

final class ChatService
{
    public function __construct(private PDO $pdo) {}

    public function conversation(string $sessionKey): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM chat_conversations WHERE session_key = ? ORDER BY id DESC LIMIT 1');
        $statement->execute([$sessionKey]);
        $conversation = $statement->fetch();
        if (!$conversation) {
            $this->pdo->prepare('INSERT INTO chat_conversations (session_key, last_contact_at, personal_data_expires_at) VALUES (?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 MONTH))')->execute([$sessionKey]);
            $conversation = ['id' => (int) $this->pdo->lastInsertId(), 'status' => 'bot'];
            $this->add((int) $conversation['id'], 'bot', 'Здравствуйте! Я помощник Vega Studio. Выберите услугу в меню или подключите специалиста.');
        }
        $this->pdo->prepare('INSERT IGNORE INTO chat_assistant_state (conversation_id) VALUES (?)')->execute([$conversation['id']]);
        return $conversation;
    }

    public function startFreshConversation(string $sessionKey): array
    {
        $this->pdo->prepare('INSERT INTO chat_conversations (session_key, status, last_contact_at, personal_data_expires_at) VALUES (?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 MONTH))')->execute([$sessionKey, 'bot']);
        $conversation = ['id' => (int) $this->pdo->lastInsertId(), 'status' => 'bot'];
        $this->add((int) $conversation['id'], 'bot', 'Здравствуйте! Выберите услугу в меню или подключите специалиста.');
        $this->pdo->prepare('INSERT IGNORE INTO chat_assistant_state (conversation_id) VALUES (?)')->execute([$conversation['id']]);
        return $conversation;
    }

    public function add(int $id, string $sender, string $text, bool $meaningful = false): int
    {
        $this->pdo->prepare('INSERT INTO chat_messages (conversation_id, sender, message) VALUES (?, ?, ?)')->execute([$id, $sender, $text]);
        $messageId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE chat_conversations SET updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$id]);
        if ($meaningful && in_array($sender, ['user', 'admin'], true)) {
            $this->pdo->prepare("UPDATE chat_conversations c LEFT JOIN orders o ON o.id = c.linked_order_id
                SET c.last_contact_at = UTC_TIMESTAMP(), c.personal_data_expires_at = CASE
                WHEN o.status = 'completed' AND o.proof_saved_at IS NOT NULL AND o.obligations_completed_at IS NOT NULL
                    THEN LEAST(DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 MONTH), DATE_ADD(o.obligations_completed_at, INTERVAL 3 YEAR),
                        COALESCE(DATE_ADD(c.closed_at, INTERVAL 30 DAY), '9999-12-31 23:59:59'))
                WHEN o.id IS NOT NULL AND o.status NOT IN ('new', 'discussion', 'closed') THEN NULL
                WHEN o.status = 'closed' THEN LEAST(DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 MONTH), o.personal_data_expires_at)
                ELSE DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 MONTH) END WHERE c.id = ?")->execute([$id]);
            $this->pdo->prepare("UPDATE orders o JOIN chat_conversations c ON c.linked_order_id = o.id
                LEFT JOIN personal_data_consents p ON p.order_id = o.id AND p.purpose_code = 'project_request'
                SET o.last_contact_at = UTC_TIMESTAMP(), o.personal_data_expires_at = CASE
                WHEN o.status IN ('new', 'discussion') THEN LEAST(DATE_ADD(UTC_TIMESTAMP(), INTERVAL 6 MONTH),
                    CASE WHEN p.consent_version = 'project-request-v1' THEN p.consent_expires_at ELSE DATE_ADD(UTC_TIMESTAMP(), INTERVAL 6 MONTH) END)
                ELSE o.personal_data_expires_at END WHERE c.id = ? AND o.personal_data_erased_at IS NULL")->execute([$id]);
            $linked = $this->pdo->prepare('SELECT linked_order_id FROM chat_conversations WHERE id = ?');
            $linked->execute([$id]);
            if ($orderId = $linked->fetchColumn()) ConsentService::sync($this->pdo, (int) $orderId);
        }
        return $messageId;
    }

    public function snapshot(int $id, int $afterId = 0): array
    {
        $statement = $this->pdo->prepare('SELECT c.status, s.handoff_offered,
            (s.generation_key IS NOT NULL AND s.generation_started_at > DATE_SUB(NOW(), INTERVAL 45 SECOND)) AS assistant_typing,
            EXISTS(SELECT 1 FROM chat_admin_presence p WHERE p.conversation_id = c.id AND p.last_activity > DATE_SUB(NOW(), INTERVAL 35 SECOND)) AS admin_online,
            EXISTS(SELECT 1 FROM chat_admin_presence p WHERE p.conversation_id = c.id AND p.typing_until > NOW()) AS admin_typing
            FROM chat_conversations c LEFT JOIN chat_assistant_state s ON s.conversation_id = c.id WHERE c.id = ?');
        $statement->execute([$id]);
        $state = $statement->fetch();
        $order = $afterId === 0 ? 'DESC' : 'ASC';
        $messages = $this->pdo->prepare('SELECT id, sender, message, created_at FROM chat_messages
            WHERE conversation_id = ? AND id > ? ORDER BY id ' . $order . ' LIMIT 100');
        $messages->execute([$id, $afterId]);
        $rows = $messages->fetchAll();
        if ($afterId === 0) $rows = array_reverse($rows);
        return [
            'conversation_id' => $id,
            'status' => $state['status'],
            'assistant_typing' => $state['status'] === 'bot' && (bool) $state['assistant_typing'],
            'admin_online' => (bool) $state['admin_online'],
            'admin_typing' => $state['status'] === 'human' && (bool) $state['admin_typing'],
            'messages' => $rows
        ];
    }

    public function adminConversations(int $adminId): array
    {
        $statement = $this->pdo->prepare("SELECT c.id, c.status, c.updated_at,
            (SELECT message FROM chat_messages WHERE conversation_id = c.id ORDER BY id DESC LIMIT 1) AS last_message,
            (SELECT COUNT(*) FROM chat_messages m WHERE m.conversation_id = c.id AND m.sender = 'user'
                AND m.id > COALESCE(r.last_message_id, 0)) AS unread_count
            FROM chat_conversations c
            LEFT JOIN chat_admin_reads r ON r.conversation_id = c.id AND r.admin_id = ?
            ORDER BY (c.status = 'waiting_human') DESC, (unread_count > 0) DESC, c.updated_at DESC, c.id DESC LIMIT 100");
        $statement->execute([$adminId]);
        return $statement->fetchAll();
    }

    public function markRead(int $id, int $adminId, int $messageId): void
    {
        $this->pdo->prepare('INSERT INTO chat_admin_reads (conversation_id, admin_id, last_message_id)
            VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE last_message_id = GREATEST(last_message_id, VALUES(last_message_id))')
            ->execute([$id, $adminId, $messageId]);
    }

    public static function needsHuman(string $message, bool $offered): bool
    {
        $text = mb_strtolower(trim($message), 'UTF-8');
        if (preg_match('/\bне\s+(?:надо|нужно|хочу|зови|вызывай|подключай)|без\s+(?:человека|оператора|менеджера)/u', $text)) {
            return false;
        }
        if ($offered && preg_match('/^(?:да|давай|давайте|ага|ок|окей|хорошо|согласен|согласна|можно|конечно)[.!\s]*$/u', $text)) {
            return true;
        }
        return (bool) preg_match('/^(?:оператор|менеджер|администратор|живой человек)[.!\s]*$|(?:позов|позва|подключ|соедин|давай|поговор|общаться|нужен|нужна|хочу).{0,60}(?:человек|человеком|оператор|менеджер|администратор|специалист|консультант)/u', $text);
    }

    private function lock(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT c.status, s.handoff_offered, s.generation_key,
            (s.generation_started_at > DATE_SUB(NOW(), INTERVAL 45 SECOND)) AS pending
            FROM chat_conversations c JOIN chat_assistant_state s ON s.conversation_id = c.id WHERE c.id = ? FOR UPDATE');
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!$row) {
            throw new RuntimeException('Conversation missing');
        }
        return $row;
    }

    private function handoff(int $id): void
    {
        $this->pdo->prepare("UPDATE chat_conversations SET status = 'waiting_human' WHERE id = ?")->execute([$id]);
        $this->clearGeneration($id);
        $this->add($id, 'bot', 'Запрос на подключение специалиста сохранён. Продолжить разговор можно здесь, на сайте.');
    }

    private function clearGeneration(int $id): void
    {
        $this->pdo->prepare('UPDATE chat_assistant_state SET generation_key = NULL, generation_started_at = NULL, handoff_offered = 0 WHERE conversation_id = ?')->execute([$id]);
    }

    public function cancelWaiting(int $id): void
    {
        $this->pdo->beginTransaction();
        try {
            $state = $this->lock($id);
            if ($state['status'] !== 'waiting_human') {
                throw new DomainException('Отменить можно только ожидание специалиста.', 409);
            }
            $this->pdo->prepare("UPDATE chat_conversations SET status = 'bot' WHERE id = ?")->execute([$id]);
            $this->clearGeneration($id);
            $this->add($id, 'bot', 'Вызов специалиста отменён. Выберите вопрос в меню помощника.');
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    public function beginMessage(int $id, string $text, ?string $expectedStatus = null): array
    {
        $this->pdo->beginTransaction();
        try {
            $state = $this->lock($id);
            if ($expectedStatus !== null && $state['status'] !== $expectedStatus) {
                throw new DomainException('Режим чата изменился. Обновите чат и повторите действие.', 409);
            }
            if ($state['status'] === 'closed') {
                throw new DomainException('Диалог завершён.', 409);
            }
            if ($expectedStatus !== null && $state['status'] !== $expectedStatus) {
                throw new DomainException('Статус чата изменился. Попробуйте ещё раз.', 409);
            }
            $human = $state['status'] === 'bot' && self::needsHuman($text, (bool) $state['handoff_offered']);
            if (!$human && $state['status'] === 'bot' && $state['generation_key'] && $state['pending']) {
                throw new DomainException('Дождитесь ответа на предыдущее сообщение.', 409);
            }
            $this->add($id, 'user', $text, in_array($state['status'], ['waiting_human', 'human'], true));
            $key = null;
            if ($human) {
                $this->handoff($id);
            } elseif ($state['status'] === 'bot') {
                $key = bin2hex(random_bytes(16));
                $this->pdo->prepare('UPDATE chat_assistant_state SET generation_key = ?, generation_started_at = NOW(), handoff_offered = 0 WHERE conversation_id = ?')->execute([$key, $id]);
            }
            $this->pdo->commit();
            return ['key' => $key, 'handoff' => $human];
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    public function finishMessage(int $id, string $key, array $reply): bool
    {
        // Never hold a database lock during an LLM request; reject stale replies here.
        $this->pdo->beginTransaction();
        try {
            $state = $this->lock($id);
            $handoff = false;
            if ($state['status'] === 'bot' && $state['generation_key'] === $key) {
                $handoff = (bool) ($reply['handoff'] ?? false);
                if ($handoff) {
                    $this->handoff($id);
                } else {
                    $this->add($id, 'bot', $reply['text']);
                    $this->clearGeneration($id);
                    $this->pdo->prepare('UPDATE chat_assistant_state SET handoff_offered = ? WHERE conversation_id = ?')->execute([(int) ($reply['offered'] ?? false), $id]);
                }
            }
            $this->pdo->commit();
            return $handoff;
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    public function adminAction(int $id, int $adminId, string $action, string $value = ''): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT IGNORE INTO chat_assistant_state (conversation_id) SELECT id FROM chat_conversations WHERE id = ?')->execute([$id]);
            $state = $this->lock($id);
            if ($action === 'reply' && !in_array($state['status'], ['waiting_human', 'human'], true)) {
                throw new DomainException('Сначала посетитель должен вызвать специалиста.', 409);
            }
            if ($action === 'status' && $value === 'human' && !in_array($state['status'], ['waiting_human', 'human'], true)) {
                throw new DomainException('Нет активного запроса специалиста.', 409);
            }
            if ($action === 'reply' || $action === 'status') {
                $status = $action === 'reply' ? 'human' : $value;
                if (!in_array($status, ['bot', 'waiting_human', 'human', 'closed'], true)) {
                    throw new DomainException('Некорректный статус.', 422);
                }
                if ($action === 'reply') {
                    if (trim($value) === '' || mb_strlen($value) > 4000) {
                        throw new DomainException('Ответ должен содержать от 1 до 4000 символов.', 422);
                    }
                    $this->add($id, 'admin', trim($value), true);
                }
                $this->pdo->prepare("UPDATE chat_conversations SET status = ?, closed_at = CASE WHEN ? = 'closed' THEN COALESCE(closed_at, UTC_TIMESTAMP()) ELSE NULL END WHERE id = ?")->execute([$status, $status, $id]);
                if ($status === 'closed') {
                    $this->pdo->prepare("UPDATE chat_conversations c LEFT JOIN orders o ON o.id = c.linked_order_id
                        SET c.personal_data_expires_at = LEAST(c.personal_data_expires_at, DATE_ADD(c.closed_at, INTERVAL 30 DAY))
                        WHERE c.id = ? AND (o.id IS NULL OR o.status IN ('new', 'discussion', 'closed')
                            OR (o.status = 'completed' AND o.proof_saved_at IS NOT NULL AND o.obligations_completed_at IS NOT NULL))")->execute([$id]);
                }
                $this->clearGeneration($id);
                $this->pdo->prepare('UPDATE chat_admin_presence SET typing_until = NULL WHERE conversation_id = ?')->execute([$id]);
            }
            $typing = $action === 'typing' && $value === '1';
            $this->pdo->prepare('INSERT INTO chat_admin_presence (conversation_id, admin_id, last_activity, typing_until)
                VALUES (?, ?, NOW(), IF(? = 1, DATE_ADD(NOW(), INTERVAL 7 SECOND), NULL))
                ON DUPLICATE KEY UPDATE last_activity = NOW(), typing_until = VALUES(typing_until)')
                ->execute([$id, $adminId, (int) $typing]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    public function telegramAdminAction(int $id, string $action, string $value = ''): void
    {
        throw new DomainException('Ответы доступны только в админке сайта.', 410);
    }
}
