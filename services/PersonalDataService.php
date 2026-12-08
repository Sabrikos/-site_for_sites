<?php

declare(strict_types=1);
require_once __DIR__ . '/ConsentService.php';
require_once __DIR__ . '/DestructionAudit.php';

final class PersonalDataService
{
    private const EXPIRED_ORDER = "personal_data_erased_at IS NULL AND (
        (status IN ('new', 'discussion', 'closed') AND personal_data_expires_at <= UTC_TIMESTAMP())
        OR (status = 'completed' AND proof_saved_at IS NOT NULL AND obligations_completed_at IS NOT NULL
            AND DATE_ADD(obligations_completed_at, INTERVAL 3 YEAR) <= UTC_TIMESTAMP()))";

    public static function previewExpired(PDO $pdo): array
    {
        // Predict sync() through SELECTs only. No client or audit writes.
        $preview=(new DestructionAudit($pdo))->previewExpired();
        $phases=$preview['phases'];
        return [
            'orders' => $phases['order_contacts']['candidate_records'],
            'archive_comments' => $phases['archive_comments']['candidate_records'],
            'conversations' => $phases['conversations']['candidate_records'],
            'consent_evidence' => $phases['consents']['candidate_records'],
            'analytics_consents' => $phases['analytics']['candidate_records'],
            'telegram_profiles' => (int) $pdo->query('SELECT COUNT(*) FROM telegram_profiles WHERE personal_data_expires_at <= UTC_TIMESTAMP()')->fetchColumn(),
            'completed_orders_needing_review' => (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE status = 'completed'
                AND personal_data_erased_at IS NULL AND (proof_saved_at IS NULL OR obligations_completed_at IS NULL)")->fetchColumn(),
            'audit_preview' => $preview,
        ];
    }

    public static function withdrawAndErase(PDO $pdo, int $orderId, string $channel): bool
    {
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT id FROM orders WHERE id = ? FOR UPDATE');
            $lock->execute([$orderId]);
            $consent = $pdo->prepare(
                'UPDATE personal_data_consents
                 SET withdrawn_at = COALESCE(withdrawn_at, UTC_TIMESTAMP()), withdrawal_channel = ?
                 WHERE order_id = ?'
            );
            $consent->execute([mb_substr($channel, 0, 30, 'UTF-8'), $orderId]);
            ConsentService::sync($pdo, $orderId);

            $order = $pdo->prepare(
                "UPDATE orders
                 SET customer_name = 'Удалено по требованию субъекта', phone = '', project_comment = NULL,
                     contact_method = NULL, telegram_username = NULL,
                     personal_data_erased_at = COALESCE(personal_data_erased_at, UTC_TIMESTAMP())
                 WHERE id = ? AND personal_data_erased_at IS NULL"
            );
            $order->execute([$orderId]);
            $changed = $order->rowCount() === 1;
            $chats = $pdo->prepare('SELECT id FROM chat_conversations WHERE linked_order_id = ? FOR UPDATE');
            $chats->execute([$orderId]);
            self::eraseConversations($pdo, array_map('intval', $chats->fetchAll(PDO::FETCH_COLUMN)));
            $pdo->commit();
            return $changed;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    public static function eraseExpired(PDO $pdo, ?DestructionAudit $audit = null, ?string $runId = null): array
    {
        if($pdo->inTransaction()) throw new LogicException('Audited maintenance cannot nest transactions');
        $audit ??= new DestructionAudit($pdo);
        $ownsRun=$runId===null;
        $runId ??= $audit->start();
        try {
            $pdo->beginTransaction();
            ConsentService::sync($pdo);
            $pdo->commit();
            $result=[];
            foreach(['orders'=>'order_contacts','archive_comments'=>'archive_comments','consent_evidence'=>'consents','conversations'=>'conversations'] as $key=>$operation){
                $result[$key]=0;
                do{$changed=$audit->eraseBatch($runId,$operation);$result[$key]+=$changed;}while($changed===500);
                if ($operation === 'order_contacts') {
                    // End hosting permissions only after the erasure was actually committed.
                    $pdo->beginTransaction();
                    ConsentService::syncHosting($pdo);
                    $pdo->commit();
                }
            }

            // Preserve existing Telegram TTL cleanup, explicitly outside this act.
            $pdo->beginTransaction();
            $telegramIds = array_map('intval', $pdo->query(
                'SELECT chat_id FROM telegram_profiles
                 WHERE personal_data_expires_at IS NOT NULL AND personal_data_expires_at <= UTC_TIMESTAMP()'
            )->fetchAll(PDO::FETCH_COLUMN));
            if ($telegramIds !== []) {
                $placeholders = implode(',', array_fill(0, count($telegramIds), '?'));
                $pdo->prepare("DELETE FROM telegram_relays WHERE client_chat_id IN ($placeholders)")
                    ->execute($telegramIds);
                $pdo->prepare("DELETE FROM telegram_sessions WHERE chat_id IN ($placeholders)")
                    ->execute($telegramIds);
                $pdo->prepare("DELETE FROM telegram_profiles WHERE chat_id IN ($placeholders)")
                    ->execute($telegramIds);
            }

            $result['telegram_profiles']=count($telegramIds);
            $pdo->commit();
            if($ownsRun)$audit->finish($runId);
            return $result;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            try{$audit->finish($runId,true);}catch(Throwable){}
            throw $error;
        }
    }

    private static function eraseConversations(PDO $pdo, array $ids): void
    {
        if ($ids === []) return;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("UPDATE telegram_sessions SET conversation_id = NULL WHERE conversation_id IN ($placeholders)")->execute($ids);
        foreach (['telegram_assignments', 'chat_admin_reads', 'chat_admin_presence', 'chat_assistant_state', 'chat_messages'] as $table) {
            $pdo->prepare("DELETE FROM $table WHERE conversation_id IN ($placeholders)")->execute($ids);
        }
        $pdo->prepare("DELETE FROM chat_conversations WHERE id IN ($placeholders)")->execute($ids);
    }
}
