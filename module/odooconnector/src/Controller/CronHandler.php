<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OdooConnector\Controller;

use AppDezigner\ConnectorCore\Sync\Deadline;
use AppDezigner\ConnectorCore\Sync\SyncReport;
use AppDezigner\OdooClient\Exception\ConfigurationException;
use OdooConnector\ConnectorFactory;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Cron URL: checks the token, runs what is due within a web-friendly time budget.
 */
final class CronHandler
{
    private const BUDGET_SECONDS = 45;

    public function __construct(private readonly ConnectorFactory $factory)
    {
    }

    /**
     * @return array{int, array<string, mixed>} HTTP status, JSON body
     */
    public function handle(string $token): array
    {
        $expected = $this->factory->configuration()->cronToken();
        if ('' === $expected || !hash_equals($expected, $token)) {
            return [403, ['error' => 'Invalid token']];
        }

        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            set_time_limit(300);
        }
        try {
            $reports = $this->factory->run(Deadline::in(self::BUDGET_SECONDS));
        } catch (ConfigurationException $e) {
            return [503, ['error' => $e->getMessage()]];
        }

        $failed = [] !== array_filter($reports, static fn (SyncReport $report): bool => !$report->isSuccess());
        $summary = [];
        foreach ($reports as $report) {
            $summary[$report->channel] = $report->summary();
        }

        return [$failed ? 500 : 200, ['success' => !$failed, 'channels' => (object) $summary]];
    }
}
