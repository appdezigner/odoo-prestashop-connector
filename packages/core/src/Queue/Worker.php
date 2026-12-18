<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Queue;

use AppDezigner\ConnectorCore\Contract\AdminNotifier;
use AppDezigner\ConnectorCore\Contract\Clock;
use AppDezigner\ConnectorCore\Contract\JobQueue;
use AppDezigner\ConnectorCore\Dto\Job;
use AppDezigner\ConnectorCore\Log\Redactor;
use AppDezigner\ConnectorCore\Sync\Deadline;
use AppDezigner\ConnectorCore\Sync\SyncReport;
use AppDezigner\OdooClient\Exception\AuthenticationException;
use AppDezigner\OdooClient\Exception\ConfigurationException;
use AppDezigner\OdooClient\Exception\ConnectionException;
use AppDezigner\OdooClient\Exception\OdooException;
use Psr\Log\LoggerInterface;

/**
 * Drains the job queue. Must run under the queue lock.
 */
final class Worker
{
    /**
     * @param array<string, callable(array<string, mixed>): void> $handlers job type => handler
     */
    public function __construct(
        private readonly JobQueue $queue,
        private readonly array $handlers,
        private readonly Clock $clock,
        private readonly AdminNotifier $notifier,
        private readonly Redactor $redactor,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function run(SyncReport $report, Deadline $deadline): void
    {
        $recovered = $this->queue->recoverInterrupted();
        if ($recovered > 0) {
            $this->logger->warning('Interrupted jobs put back in the queue', ['count' => $recovered]);
        }

        while (true) {
            if ($deadline->passed()) {
                $report->complete = false;

                return;
            }
            $job = $this->queue->claim($this->clock->now());
            if (null === $job) {
                return;
            }
            try {
                $handler = $this->handlers[$job->type] ?? throw new \LogicException(sprintf('Unknown job type "%s".', $job->type));
                $handler($job->payload);
                $this->queue->complete($job);
                ++$report->updated;
            } catch (\Throwable $e) {
                ++$report->failed;
                $this->handleFailure($job, $e);
                if ($e instanceof ConnectionException || $e instanceof AuthenticationException || $e instanceof ConfigurationException) {
                    // Odoo is out of reach: keep the other jobs untouched, with all their attempts.
                    throw $e;
                }
            }
        }
    }

    private function handleFailure(Job $job, \Throwable $e): void
    {
        $error = $this->redactor->text($e->getMessage());
        // Only Odoo can fail temporarily. Anything else would fail the same way again.
        $delay = $e instanceof OdooException && $e->isRetryable() ? RetryPolicy::delayAfter($job->attempts + 1) : null;
        $context = ['job_id' => $job->id, 'type' => $job->type, 'attempt' => $job->attempts + 1] + $job->payload;

        if (null !== $delay) {
            $this->queue->retry($job, $this->clock->now()->modify(sprintf('+%d minutes', $delay)), $error);
            $this->logger->warning(sprintf('%s. New attempt in %d min.', rtrim($error, '.'), $delay), $context);

            return;
        }

        $this->queue->fail($job, $error);
        $this->logger->error($error, $context);
        try {
            $this->notifier->jobFailed($job, $error);
        } catch (\Throwable $mailError) {
            $this->logger->warning('The administrator could not be notified', ['exception' => $mailError]);
        }
    }
}
