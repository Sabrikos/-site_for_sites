<?php
declare(strict_types=1);

final class DiagnosticLog
{
    public const RETENTION_DAYS = 14;
    private const EVENTS = [
        'Telegram request skipped: token is empty' => ['method'],
        'Telegram request failed' => ['method', 'http_code'],
        'Telegram API rejected request' => ['method', 'error_code'],
        'Telegram support notification skipped: support chat id is empty' => [],
        'Telegram support notification failed' => [],
        'Website specialist alert delivery failed' => [],
        'Handoff notification failed' => [],
        'Chat endpoint failed' => ['type'],
        'Dashboard chat metric skipped' => ['type'],
        'Database connection failed' => ['type'],
        'Website order notification was not delivered' => [],
        'Lead create failed' => ['type'],
        'Order create failed' => ['type'],
        'Admin chat failed' => ['type'],
        'AI request failed' => ['type'],
        'AI transport unavailable' => ['status'],
        'Website notification delivery failed' => ['kind'],
    ];

    public static function line(string $event, array $context, DateTimeImmutable $now): string
    {
        $allowed = self::EVENTS[$event] ?? [];
        if (!array_key_exists($event, self::EVENTS)) $event = 'Unrecognized diagnostic event';
        $safe = [];
        foreach ($allowed as $key) {
            $value = $context[$key] ?? null;
            if ($key === 'type' && is_string($value) && in_array($value, [
                'Exception', 'Error', 'TypeError', 'ValueError', 'PDOException', 'RuntimeException',
                'DomainException', 'InvalidArgumentException', 'LogicException', 'JsonException',
            ], true)) $safe[$key] = $value;
            if ($key === 'method' && is_string($value) && in_array($value, [
                'sendMessage', 'editMessageText', 'sendChatAction', 'answerCallbackQuery',
            ], true)) $safe[$key] = $value;
            if ($key === 'kind' && in_array($value, ['chat', 'order'], true)) $safe[$key] = $value;
            if (in_array($key, ['http_code', 'status', 'error_code'], true)
                && is_int($value) && $value >= 0 && $value <= 599) $safe[$key] = $value;
        }
        return '[' . $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') . ' UTC] '
            . $event . ($safe ? ' ' . json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : '') . PHP_EOL;
    }

    public static function write(string $directory, string $event, array $context = []): void
    {
        // Failure to write diagnostics must not interrupt an order or chat request.
        if (is_link($directory)) return;
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) return;
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $path = $directory . '/diagnostic-' . $now->format('Y-m-d') . '.log';
        if (is_link($path)) return;
        @file_put_contents($path, self::line($event, $context, $now), FILE_APPEND | LOCK_EX);
    }

    public static function maintain(string $directory, bool $apply, ?DateTimeImmutable $now = null): array
    {
        if (is_link($directory)) throw new RuntimeException('Diagnostic directory must not be a link.');
        $result = ['expired_files' => 0, 'deleted_files' => 0, 'legacy_log_present' => is_file($directory . '/app.log')];
        if (!is_dir($directory)) return $result;
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'));
        // Keep today and the preceding 13 UTC dates. Daily rotation may erase a
        // late-day entry earlier than 14 full days; it never grants an extra day.
        $cutoff = $now->modify('-' . (self::RETENTION_DAYS - 1) . ' days')->format('Y-m-d');
        $files = glob($directory . '/diagnostic-????-??-??.log');
        if ($files === false) throw new RuntimeException('Cannot list diagnostic files.');
        foreach ($files as $path) {
            if (is_link($path) || !is_file($path)) continue;
            if (!preg_match('/^diagnostic-(\d{4}-\d{2}-\d{2})\.log$/D', basename($path), $match)) continue;
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $match[1], new DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d') !== $match[1] || $match[1] >= $cutoff) continue;
            $result['expired_files']++;
            if ($apply) {
                if (!@unlink($path)) throw new RuntimeException('Cannot remove an expired diagnostic file.');
                $result['deleted_files']++;
            }
        }
        // app.log predates the allowlist and is intentionally never deleted here.
        return $result;
    }
}
