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

use AppDezigner\ConnectorCore\Sync\Deadline;
use AppDezigner\ConnectorCore\Sync\SyncRunner;
use OdooConnector\ConnectorFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class SyncCommand extends Command
{
    public function __construct(private readonly ConnectorFactory $factory)
    {
        parent::__construct('odooconnector:sync');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Synchronises PrestaShop with Odoo')
            ->addArgument('channel', InputArgument::OPTIONAL, implode(', ', SyncRunner::CHANNELS) . '. Without it, runs every channel that is due.')
            ->addOption('full', null, InputOption::VALUE_NONE, 'Read everything again instead of the latest changes (products, shipments)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $channel = $input->getArgument('channel');
        $full = (bool) $input->getOption('full');
        if ($full && null === $channel) {
            $output->writeln('<error>--full needs a channel, e.g. odooconnector:sync products --full</error>');

            return 2;
        }

        try {
            $reports = $this->factory->run(Deadline::none(), null === $channel ? null : (string) $channel, $full);
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $exitCode = 0;
        foreach ($reports as $report) {
            $tag = $report->isSuccess() ? 'info' : 'error';
            $output->writeln(sprintf('<%1$s>%2$s</%1$s>: %3$s', $tag, $report->channel, $report->summary()));
            $exitCode = $report->isSuccess() ? $exitCode : 1;
        }

        return $exitCode;
    }
}
