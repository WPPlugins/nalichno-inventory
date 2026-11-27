<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Storage;

use Throwable;

final class Commands
{
    private bool $running = false;

    public function __construct(private readonly Database $db)
    {
    }

    /** Transaction-safe row helpers must share this command coordinator. */
    public function assertRunning(): void
    {
        if (!$this->running) throw new StorageException('transaction_required');
    }

    public function run(string $key, int $actor, string $operation, array $payload, callable $change): array
    {
        return $this->execute($key, $actor, $operation, $payload, $change, false);
    }

    /** Actor zero is reserved for automatic order events, never privileged staff actions. */
    public function runAutomation(string $key, string $operation, array $payload, callable $change): array
    {
        if (!in_array($operation, ['workflow.reserve', 'workflow.release', 'external.checkout'], true)) {
            throw new StorageException('invalid_command');
        }
        return $this->execute($key, 0, $operation, $payload, $change, true);
    }

    private function execute(string $key, int $actor, string $operation, array $payload, callable $change, bool $system): array
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return $this->executeOnce($key, $actor, $operation, $payload, $change, $system);
            } catch (StorageException $error) {
                // executeOnce has explicitly rolled back and reset its guard.
                // Never retry transport errors or an uncertain COMMIT outcome.
                if ($error->getCode() !== 1020 || $attempt >= 2) throw $error;
            }
        }
    }

    private function executeOnce(string $key, int $actor, string $operation, array $payload, callable $change, bool $system): array
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{16,128}$/D', $key) || ($actor < 1 && !$system) || $this->running) {
            throw new StorageException('invalid_command');
        }
        $commandKey = hash('sha256', $key);
        $requestHash = self::fingerprint($actor, $operation, $payload);
        $table = $this->db->table('commands');
        $this->db->execute('START TRANSACTION');
        $this->running = true;
        $committing = false;
        try {
            // The unique row serializes concurrent retries. A failed transaction
            // removes the receipt too; an uncertain successful result can be replayed.
            $this->db->execute(
                "INSERT INTO `$table` (command_key,request_hash,actor_id,operation,created_at)
                 VALUES (%s,%s,%d,%s,%s) ON DUPLICATE KEY UPDATE command_key=command_key",
                [$commandKey, $requestHash, $actor, $operation, gmdate('Y-m-d H:i:s')]
            );
            $rows = $this->db->rows("SELECT * FROM `$table` WHERE command_key=%s FOR UPDATE", [$commandKey]);
            $receipt = $rows[0] ?? [];
            if (!hash_equals($requestHash, (string) ($receipt['request_hash'] ?? ''))) {
                throw new StorageException('command_conflict');
            }
            if ($receipt['result'] !== null) {
                $result = json_decode($receipt['result'], true, 512, JSON_THROW_ON_ERROR);
            } else {
                $result = $change($commandKey);
                if (!is_array($result)) {
                    throw new StorageException('invalid_command_result');
                }
                $this->db->execute("UPDATE `$table` SET result=%s WHERE command_key=%s", [
                    json_encode($result, JSON_THROW_ON_ERROR), $commandKey,
                ]);
            }
            $committing = true;
            $this->db->execute('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $this->db->execute('ROLLBACK');
            if ($committing && $error instanceof StorageException && $error->getCode() === 1020) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the internal failure code and previous exception.
                throw new StorageException($error->getMessage(), 0, $error);
            }
            throw $error;
        } finally {
            $this->running = false;
        }
    }

    public static function fingerprint(int $actor, string $operation, array $payload): string
    {
        $canonical = static function (mixed $value) use (&$canonical): mixed {
            if (!is_array($value)) {
                return $value;
            }
            if (!array_is_list($value)) {
                ksort($value);
            }
            return array_map($canonical, $value);
        };
        return hash('sha256', json_encode([$actor, $operation, $canonical($payload)], JSON_THROW_ON_ERROR));
    }
}
