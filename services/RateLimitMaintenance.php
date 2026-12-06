<?php
declare(strict_types=1);

final class RateLimitMaintenance
{
    private const TABLES = ['app_rate_limits', 'assistant_limits'];
    private const BATCH_SIZE = 500;

    public static function run(PDO $pdo, bool $apply, ?int $now = null): array
    {
        // Match producers' PHP date() convention for DATETIME and freeze cutoff.
        $cutoff = date('Y-m-d H:i:s', $now ?? time());
        $result = [];
        if ($apply && $pdo->inTransaction()) throw new LogicException('Rate-limit cleanup requires its own transaction.');
        if ($apply) $pdo->beginTransaction();
        try {
            foreach (self::TABLES as $table) {
                if (!$apply) {
                    $query = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE expires_at <= ?");
                    $query->execute([$cutoff]);
                    $result[$table] = ['expired_records'=>(int) $query->fetchColumn(), 'deleted_records'=>0];
                    continue;
                }
                $deleted = 0;
                $query = $pdo->prepare("SELECT bucket FROM $table WHERE expires_at <= ? ORDER BY expires_at, bucket LIMIT " . self::BATCH_SIZE);
                do {
                    $query->execute([$cutoff]);
                    $buckets = $query->fetchAll(PDO::FETCH_COLUMN);
                    $query->closeCursor();
                    if ($buckets === []) break;
                    $marks = implode(',', array_fill(0, count($buckets), '?'));
                    // Recheck expiry on DELETE; live counters must remain intact.
                    $delete = $pdo->prepare("DELETE FROM $table WHERE expires_at <= ? AND bucket IN ($marks)");
                    $delete->execute(array_merge([$cutoff], $buckets));
                    $deleted += $delete->rowCount();
                } while (count($buckets) === self::BATCH_SIZE);
                $result[$table] = ['deleted_records'=>$deleted];
            }
            if ($apply) $pdo->commit();
            return $result;
        } catch (Throwable $error) {
            if ($apply && $pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }
}
