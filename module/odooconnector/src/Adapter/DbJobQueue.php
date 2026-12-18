<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OdooConnector\Adapter;

use AppDezigner\ConnectorCore\Contract\Clock;
use AppDezigner\ConnectorCore\Contract\JobQueue;
use AppDezigner\ConnectorCore\Dto\Job;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class DbJobQueue implements JobQueue
{
    private const TABLE = _DB_PREFIX_ . 'odooconn_job';
    private const DATE = 'Y-m-d H:i:s';

    public function __construct(
        private readonly Database $database,
        private readonly Clock $clock,
    ) {
    }

    public function enqueue(string $type, array $payload, string $idempotencyKey): bool
    {
        $now = $this->now();

        return 1 === $this->database->execute(sprintf(
            'INSERT IGNORE INTO `%s` (`type`, `payload`, `next_run_at`, `idempotency_key`, `created_at`, `updated_at`) VALUES (%s, %s, %s, %s, %s, %s)',
            self::TABLE,
            $this->database->quote($type),
            $this->database->quote(json_encode($payload, JSON_THROW_ON_ERROR)),
            $now,
            $this->database->quote($idempotencyKey),
            $now,
            $now,
        ));
    }

    public function claim(\DateTimeImmutable $now): ?Job
    {
        $row = $this->database->row(sprintf(
            "SELECT * FROM `%s` WHERE `status` = 'pending' AND `next_run_at` <= %s ORDER BY `next_run_at`, `id_job` LIMIT 1",
            self::TABLE,
            $this->database->quote($now->format(self::DATE)),
        ));
        if (null === $row || 1 !== $this->update((int) $row['id_job'], "`status` = 'running'", 'pending')) {
            return null;
        }
        $payload = json_decode((string) $row['payload'], true);

        return new Job((int) $row['id_job'], (string) $row['type'], is_array($payload) ? $payload : [], (int) $row['attempts'], (string) $row['idempotency_key']);
    }

    public function complete(Job $job): void
    {
        $this->update($job->id, "`status` = 'done', `last_error` = NULL");
    }

    public function retry(Job $job, \DateTimeImmutable $at, string $error): void
    {
        $this->update($job->id, sprintf(
            "`status` = 'pending', `attempts` = `attempts` + 1, `next_run_at` = %s, `last_error` = %s",
            $this->database->quote($at->format(self::DATE)),
            $this->database->quote($error),
        ));
    }

    public function fail(Job $job, string $error): void
    {
        $this->update($job->id, sprintf("`status` = 'failed', `attempts` = `attempts` + 1, `last_error` = %s", $this->database->quote($error)));
    }

    public function recoverInterrupted(): int
    {
        return $this->database->execute(sprintf("UPDATE `%s` SET `status` = 'pending', `updated_at` = %s WHERE `status` = 'running'", self::TABLE, $this->now()));
    }

    // --- Back office ---

    /**
     * Puts failed jobs back in the queue with all their attempts.
     *
     * @param int|null $jobId null for every failed job
     */
    public function relaunch(?int $jobId): int
    {
        return $this->database->execute(sprintf(
            "UPDATE `%s` SET `status` = 'pending', `attempts` = 0, `next_run_at` = %s, `updated_at` = %s WHERE `status` = 'failed'%s",
            self::TABLE,
            $this->now(),
            $this->now(),
            null === $jobId ? '' : ' AND `id_job` = ' . $jobId,
        ));
    }

    /**
     * @return array<string, int> status => number of jobs
     */
    public function counts(): array
    {
        $counts = ['pending' => 0, 'running' => 0, 'done' => 0, 'failed' => 0];
        foreach ($this->database->rows('SELECT `status`, COUNT(*) AS total FROM `' . self::TABLE . '` GROUP BY `status`') as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?string $status, int $page, int $perPage): array
    {
        $where = null === $status ? '' : 'WHERE `status` = ' . $this->database->quote($status);

        return array_map(static function (array $row): array {
            $payload = json_decode((string) $row['payload'], true);
            $row['id_order'] = (int) ($payload['id_order'] ?? 0);

            return $row;
        }, $this->database->rows(sprintf(
            'SELECT * FROM `%s` %s ORDER BY `id_job` DESC LIMIT %d, %d',
            self::TABLE,
            $where,
            max(0, $page - 1) * $perPage,
            $perPage,
        )));
    }

    private function update(int $jobId, string $values, ?string $expectedStatus = null): int
    {
        return $this->database->execute(sprintf(
            'UPDATE `%s` SET %s, `updated_at` = %s WHERE `id_job` = %d%s',
            self::TABLE,
            $values,
            $this->now(),
            $jobId,
            null === $expectedStatus ? '' : ' AND `status` = ' . $this->database->quote($expectedStatus),
        ));
    }

    private function now(): string
    {
        return $this->database->quote($this->clock->now()->format(self::DATE));
    }
}
