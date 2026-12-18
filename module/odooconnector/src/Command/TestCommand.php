<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OdooConnector\Command;

use OdooConnector\ConnectorFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class TestCommand extends Command
{
    public function __construct(private readonly ConnectorFactory $factory)
    {
        parent::__construct('odooconnector:test');
    }

    protected function configure(): void
    {
        $this->setDescription('Tests the connection to Odoo and the rights of the integration user');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $checks = $this->factory->connectionTester()->run();
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $tags = ['success' => 'info', 'warning' => 'comment', 'danger' => 'error'];
        foreach ($checks as $check) {
            $output->writeln(sprintf('<%1$s>%2$s</%1$s>: %3$s', $tags[$check['level']], $check['label'], $check['detail']));
        }

        return in_array('danger', array_column($checks, 'level'), true) ? 1 : 0;
    }
}
