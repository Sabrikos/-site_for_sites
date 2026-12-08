<?php

declare(strict_types=1);
require_once __DIR__ . '/RetentionPolicy.php';

final class ConsentService
{
    public const PURPOSE_CODE = 'hosting_storage';
    public const CONSENT_VERSION = 'hosting-storage-2026-12-08-v1';
    public const PRIVACY_POLICY_VERSION = '2026-12-08-v1';
    public const EVIDENCE_MONTHS = 36;
    // Active evidence is ineligible for erasure. This technical value is never a public retention term.
    public const ACTIVE_EVIDENCE_RETENTION = '9999-12-31 23:59:59';
    public const CHECKBOX_TEXT = 'Даю согласие на передачу моих персональных данных хостинг-провайдеру SpaceWeb для обработки и хранения.';
    private const OPERATOR_TEXT = 'Я свободно, своей волей и в своём интересе даю Полехиной Ксении Евгеньевне, физическому лицу — плательщику НПД, действующему под обозначением Vega Studio, согласие на передачу моих персональных данных хостинг-провайдеру SpaceWeb для обработки и хранения. Сайт: vegastud1o.ru. Место деятельности оператора: Россия, Ростовская область, г. Ростов-на-Дону. Контакты по вопросам данных: Ve9a.Studio@yandex.ru, +7 938 116-31-64.';
    private const PURPOSE_TEXT = 'Цель согласия — техническое размещение и хранение данных моего обращения и возникшего из него заказа в системе сайта. Получатель — ООО «СпейсВэб» (SpaceWeb), ИНН 7813376370. Это обеспечивает приём обращения через сайт, работу с заказом и хранение необходимых подтверждений его условий и исполнения.';
    private const BASIS_TEXT = 'Необходимые для ответа на мою инициативную заявку уточнение задачи, подготовка предложения, заключение и исполнение договора осуществляются оператором на основании пункта 5 части 1 статьи 6 Федерального закона № 152-ФЗ. Настоящее согласие относится к передаче и размещению данных в SpaceWeb и не подменяет договорное основание. Для необходимого взаимодействия с представителем организации применяется самостоятельное законное основание, указанное в политике.';
    private const DATA_TEXT = 'Согласие охватывает указанные мною имя, номер телефона, предпочтительный способ связи, имя пользователя в Telegram при выборе этого способа, выбранные услуги или тарифы, описание задачи, пожелания, срочность и дополнительные возможности проекта, дату, источник и идентификатор обращения. При возникновении заказа — необходимые сведения о согласованных условиях и ходе его исполнения, размещаемые в системе сайта. Оператор не должен размещать избыточные для этих целей сведения.';
    private const PROCESS_TEXT = 'В пределах указанной цели разрешаю передачу данных ООО «СпейсВэб» для записи, систематизации, накопления, хранения, уточнения и извлечения в инфраструктуре хостинга, резервного копирования, хранения и восстановления копий при необходимости, блокирования, удаления и уничтожения. Размещение и резервирование выполняются автоматизированно; оператор может просматривать данные и работать с ними вручную. Условия размещения и хранения раскрыты в политике обработки персональных данных.';
    private const TERM_TEXT = 'Согласие действует с момента самостоятельной отметки и отправки формы до достижения цели размещения и хранения данных либо до отзыва. Сроки самих данных ограничены политикой: заявка без заказа — не более шести месяцев после последнего содержательного общения, а при его отсутствии — после получения заявки; необходимые подтверждения выполненного заказа — три года после завершения всех обязательств. При достижении цели раньше применяется более ранний срок. Переход заявки в работу сам по себе не прекращает это согласие. Оно не продлевает сроки хранения данных. Прекращение размещения основных данных фиксируется при их удалении из системы сайта; порядок удаления резервных копий описан в политике.';
    private const EVIDENCE_TEXT = 'Минимальное подтверждение этого согласия сохраняется в течение его действия и три календарных года после прекращения или отзыва для подтверждения законности обработки и защиты прав. В него входят дата, источник, цель, принятый текст и его версия, версия политики и необходимые проверочные сведения. Этот выбранный срок не продлевает хранение заявки и не разрешает использовать данные для иных целей.';
    private const WITHDRAW_TEXT = 'Я могу отозвать согласие, написав на Ve9a.Studio@yandex.ru и сообщив сведения, достаточные для поиска обращения. Если другого основания нет, обработка на основании согласия прекращается, а данные уничтожаются в установленный законом срок. Если необходимая обработка продолжается на самостоятельном законном основании, оператор сообщает об этом при рассмотрении требования. Наличие такого основания само по себе не разрешает продолжать передачу данных SpaceWeb без необходимого основания. Отзыв не делает незаконной ранее правомерную обработку.';
    private const LIMITS_TEXT = 'Согласие выражается отдельной отметкой и не является согласием на рекламу, распространение данных или Яндекс Метрику. Выбор об аналитике оформляется отдельно. Условия заказа согласовываются самостоятельно; подтверждение ознакомления с политикой не заменяет настоящее согласие.';
    public const CONSENT_SECTIONS = [
        ['1. Оператор', self::OPERATOR_TEXT],
        ['2. Цель и получатель данных', self::PURPOSE_TEXT],
        ['3. Отдельное договорное основание', self::BASIS_TEXT],
        ['4. Состав данных', self::DATA_TEXT],
        ['5. Действия и способы обработки', self::PROCESS_TEXT],
        ['6. Срок действия', self::TERM_TEXT],
        ['7. Подтверждение согласия', self::EVIDENCE_TEXT],
        ['8. Отзыв', self::WITHDRAW_TEXT],
        ['9. Отдельное волеизъявление', self::LIMITS_TEXT],
    ];
    public const CONSENT_TEXT = self::OPERATOR_TEXT . "\n\n" . self::PURPOSE_TEXT . "\n\n" . self::BASIS_TEXT
        . "\n\n" . self::DATA_TEXT . "\n\n" . self::PROCESS_TEXT . "\n\n" . self::TERM_TEXT
        . "\n\n" . self::EVIDENCE_TEXT . "\n\n" . self::WITHDRAW_TEXT . "\n\n" . self::LIMITS_TEXT;

    public static function hostingChoice(array $input): bool
    {
        return isset($input['spaceweb_consent']) && is_string($input['spaceweb_consent']) && $input['spaceweb_consent'] === '1';
    }

    public static function evidence(string $source, string $nonce, ?string $acceptedAt = null): array
    {
        $acceptedAt = $acceptedAt ?: gmdate('Y-m-d H:i:s');
        $acceptedTimestamp = strtotime($acceptedAt . ' UTC');
        if ($acceptedTimestamp === false) {
            throw new InvalidArgumentException('Invalid consent acceptance time.');
        }
        // Hosting permission follows its purpose, not the former project-request six-month term.
        $expiresAt = null;
        $retentionUntil = self::ACTIVE_EVIDENCE_RETENTION;
        $fingerprint = implode('|', [
            self::CONSENT_VERSION,
            self::PRIVACY_POLICY_VERSION,
            self::CONSENT_TEXT,
            $source,
            $nonce,
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            $acceptedAt,
        ]);

        return [
            'purpose_code' => self::PURPOSE_CODE,
            'consent_version' => self::CONSENT_VERSION,
            'privacy_policy_version' => self::PRIVACY_POLICY_VERSION,
            'consent_text' => self::CONSENT_TEXT,
            'source' => $source,
            'accepted_at' => $acceptedAt,
            'evidence_hash' => hash('sha256', $fingerprint),
            'retention_until' => $retentionUntil,
            'consent_expires_at' => $expiresAt,
        ];
    }

    public static function record(PDO $pdo, int $orderId, array $evidence): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO personal_data_consents
                (order_id, purpose_code, consent_version, privacy_policy_version, consent_text,
                 source, accepted_at, evidence_hash, retention_until, consent_expires_at, subject_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $orderId,
            $evidence['purpose_code'],
            $evidence['consent_version'],
            $evidence['privacy_policy_version'],
            $evidence['consent_text'],
            $evidence['source'],
            $evidence['accepted_at'],
            $evidence['evidence_hash'],
            $evidence['retention_until'],
            $evidence['consent_expires_at'],
            self::subjectHash($evidence['evidence_hash'], self::orderPhone($pdo, $orderId)),
        ]);
    }

    private static function orderPhone(PDO $pdo, int $id): string
    {
        $statement = $pdo->prepare('SELECT phone FROM orders WHERE id = ?');
        $statement->execute([$id]);
        return (string) $statement->fetchColumn();
    }

    public static function subjectHash(string $evidenceHash, string $phone): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone);
        return $digits === '' ? null : hash('sha256', $evidenceHash . '|' . $digits);
    }

    // Call inside the caller's transaction, after contact/status changes and before erasure.
    // An ended or expired consent never becomes active again without a new consent.
    public static function sync(PDO $pdo, ?int $orderId = null): void
    {
        $where = $orderId === null ? '' : ' AND p.order_id = ?';
        $params = $orderId === null ? [] : [$orderId];
        $pdo->prepare("UPDATE personal_data_consents p JOIN orders o ON o.id = p.order_id
            SET p.consent_ended_at = LEAST(p.consent_expires_at,
                COALESCE(p.withdrawn_at, '9999-12-31 23:59:59'),
                COALESCE(o.personal_data_erased_at, '9999-12-31 23:59:59'),
                CASE WHEN o.status = 'closed' THEN COALESCE(o.closed_at, UTC_TIMESTAMP()) ELSE '9999-12-31 23:59:59' END,
                CASE WHEN o.status NOT IN ('new', 'discussion', 'closed') THEN COALESCE(o.completed_at, UTC_TIMESTAMP()) ELSE '9999-12-31 23:59:59' END)
            WHERE p.purpose_code = 'project_request' AND p.consent_ended_at IS NULL
              AND (p.consent_expires_at <= UTC_TIMESTAMP() OR p.withdrawn_at IS NOT NULL
                   OR o.personal_data_erased_at IS NOT NULL OR o.status NOT IN ('new', 'discussion'))$where")->execute($params);
        $pdo->prepare("UPDATE personal_data_consents p JOIN orders o ON o.id = p.order_id
            SET p.consent_expires_at = DATE_ADD(GREATEST(p.accepted_at, COALESCE(o.last_contact_at, o.created_at)), INTERVAL 6 MONTH)
            WHERE p.purpose_code = 'project_request' AND p.consent_ended_at IS NULL
              AND p.consent_expires_at > UTC_TIMESTAMP() AND p.withdrawn_at IS NULL
              AND p.consent_version <> 'project-request-v1' AND o.personal_data_erased_at IS NULL
              AND o.status IN ('new', 'discussion')$where")->execute($params);
        $pdo->prepare("UPDATE personal_data_consents p
            SET p.retention_until = DATE_ADD(COALESCE(p.consent_ended_at, p.consent_expires_at), INTERVAL 3 YEAR)
            WHERE p.purpose_code = 'project_request'$where")->execute($params);
        $pdo->prepare("UPDATE orders o JOIN personal_data_consents p ON p.order_id = o.id
            SET o.personal_data_expires_at = LEAST(o.personal_data_expires_at, DATE_ADD(p.consent_ended_at, INTERVAL 30 DAY))
            WHERE p.purpose_code = 'project_request' AND p.consent_ended_at IS NOT NULL
              AND o.status IN ('new', 'discussion', 'closed') AND o.personal_data_erased_at IS NULL$where")->execute($params);
        self::syncHosting($pdo, $orderId);
    }

    /** New purpose only: no rewriting of historic project_request permissions or order deadlines. */
    public static function syncHosting(PDO $pdo, ?int $orderId = null): void
    {
        $where = $orderId === null ? '' : ' AND p.order_id = ?';
        $params = $orderId === null ? [] : [$orderId];
        $pdo->prepare("UPDATE personal_data_consents p JOIN orders o ON o.id = p.order_id
            SET p.consent_ended_at = LEAST(COALESCE(p.withdrawn_at, '9999-12-31 23:59:59'),
                COALESCE(o.personal_data_erased_at, '9999-12-31 23:59:59'))
            WHERE p.purpose_code = 'hosting_storage' AND p.consent_ended_at IS NULL
              AND (p.withdrawn_at IS NOT NULL OR o.personal_data_erased_at IS NOT NULL)$where")->execute($params);
        $pdo->prepare("UPDATE personal_data_consents p
            SET p.retention_until = DATE_ADD(p.consent_ended_at, INTERVAL 3 YEAR)
            WHERE p.purpose_code = 'hosting_storage' AND p.consent_ended_at IS NOT NULL$where")->execute($params);
    }

    /** SELECT-only projection of sync(), in its existing four-update order. */
    public static function previewSyncCte(string $quotedDbUtc): string
    {
        return "WITH audit_ended AS (
            SELECT p.id, p.order_id, p.purpose_code, p.accepted_at, p.consent_version,
                p.withdrawn_at, p.consent_expires_at,
                CASE WHEN p.purpose_code = 'project_request' AND p.consent_ended_at IS NULL
                    AND (p.consent_expires_at <= $quotedDbUtc OR p.withdrawn_at IS NOT NULL
                        OR o.personal_data_erased_at IS NOT NULL OR o.status NOT IN ('new','discussion'))
                THEN LEAST(p.consent_expires_at, COALESCE(p.withdrawn_at,'9999-12-31 23:59:59'),
                    COALESCE(o.personal_data_erased_at,'9999-12-31 23:59:59'),
                    CASE WHEN o.status='closed' THEN COALESCE(o.closed_at,$quotedDbUtc) ELSE '9999-12-31 23:59:59' END,
                    CASE WHEN o.status NOT IN ('new','discussion','closed') THEN COALESCE(o.completed_at,$quotedDbUtc) ELSE '9999-12-31 23:59:59' END)
                WHEN p.purpose_code = 'hosting_storage' AND p.consent_ended_at IS NULL
                    AND (p.withdrawn_at IS NOT NULL OR o.personal_data_erased_at IS NOT NULL)
                THEN LEAST(COALESCE(p.withdrawn_at,'9999-12-31 23:59:59'),COALESCE(o.personal_data_erased_at,'9999-12-31 23:59:59'))
                ELSE p.consent_ended_at END AS consent_ended_at,
                o.status AS order_status, o.personal_data_erased_at AS order_erased,
                o.last_contact_at, o.created_at AS order_created
            FROM personal_data_consents p JOIN orders o ON o.id=p.order_id
        ), audit_adjusted AS (
            SELECT e.*, CASE WHEN purpose_code='project_request' AND consent_ended_at IS NULL
                AND consent_expires_at > $quotedDbUtc AND withdrawn_at IS NULL
                AND consent_version <> 'project-request-v1' AND order_erased IS NULL
                AND order_status IN ('new','discussion')
            THEN DATE_ADD(GREATEST(accepted_at,COALESCE(last_contact_at,order_created)),INTERVAL 6 MONTH)
            ELSE consent_expires_at END AS effective_expires
            FROM audit_ended e
        ), audit_consents AS (
            SELECT p.id,p.order_id,p.purpose_code,COALESCE(a.consent_ended_at,p.consent_ended_at) AS consent_ended_at,
                CASE WHEN p.purpose_code='project_request'
                THEN DATE_ADD(COALESCE(a.consent_ended_at,a.effective_expires,p.consent_ended_at,p.consent_expires_at),INTERVAL 3 YEAR)
                WHEN p.purpose_code='hosting_storage' AND COALESCE(a.consent_ended_at,p.consent_ended_at) IS NOT NULL
                THEN DATE_ADD(COALESCE(a.consent_ended_at,p.consent_ended_at),INTERVAL 3 YEAR)
                ELSE p.retention_until END AS retention_until
            FROM personal_data_consents p LEFT JOIN audit_adjusted a ON a.id=p.id
        ), audit_orders AS (
            SELECT o.id,o.status,o.personal_data_erased_at,o.proof_saved_at,o.obligations_completed_at,
                o.customer_name,o.phone,o.telegram_username,o.project_comment,
                CASE WHEN p.consent_ended_at IS NOT NULL AND o.status IN ('new','discussion','closed')
                    AND o.personal_data_erased_at IS NULL
                THEN LEAST(o.personal_data_expires_at,DATE_ADD(p.consent_ended_at,INTERVAL 30 DAY))
                ELSE o.personal_data_expires_at END AS personal_data_expires_at
            FROM orders o LEFT JOIN audit_consents p ON p.order_id=o.id AND p.purpose_code='project_request'
        ) ";
    }
}
