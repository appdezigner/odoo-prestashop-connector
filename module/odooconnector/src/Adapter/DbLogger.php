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
use AppDezigner\ConnectorCore\Log\Redactor;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Synchronisation journal. Everything is redacted first, debug mode included.
 */
final class DbLogger extends AbstractLogger
{
    private const TABLE = _DB_PREFIX_ . 'odooconn_log';

    public function __construct(
        private readonly Database $database,
        private readonly Clock $clock,
        private readonly Redactor $redactor,
        private readonly bool $debug,
    ) {
    }

    /**
     * @param mixed $level
     * @param string|\Stringable $message untyped in the signature for PSR-3 version 1
     * @param mixed[] $context
     */
    public function log($level, $message, array $context = []): void
    {
        if (LogLevel::DEBUG === $level && !$this->debug) {
            return;
        }
        $channel = is_string($context['sync'] ?? null) ? $context['sync'] : (isset($context['job_id']) ? 'orders' : 'general');
        unset($context['sync']);
        try {
            $this->database->execute(sprintf(
                'INSERT INTO `%s` (`level`, `channel`, `message`, `context`, `created_at`) VALUES (%s, %s, %s, %s, %s)',
                self::TABLE,
                $this->database->quote((string) $level),
                $this->database->quote($channel),
                $this->database->quote($this->redactor->text((string) $message)),
                $this->database->quote(json_encode($this->redactor->context($context), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'),
                $this->database->quote($this->clock->now()->format('Y-m-d H:i:s')),
            ));
        } catch (\RuntimeException) {
            // A full or locked log table must not stop the synchronisation.
        }
    }

    public function purge(int $days): void
    {
        $limit = $this->clock->now()->modify(sprintf('-%d days', $days))->format('Y-m-d H:i:s');
        $this->database->execute(sprintf('DELETE FROM `%s` WHERE `created_at` < %s', self::TABLE, $this->database->quote($limit)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?string $level, int $page, int $perPage): array
    {
        return $this->database->rows(sprintf(
            'SELECT * FROM `%s` %s ORDER BY `id_log` DESC LIMIT %d, %d',
            self::TABLE,
            null === $level ? '' : 'WHERE `level` = ' . $this->database->quote($level),
            max(0, $page - 1) * $perPage,
            $perPage,
        ));
    }
}
