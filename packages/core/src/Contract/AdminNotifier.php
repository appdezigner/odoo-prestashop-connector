<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Contract;

use AppDezigner\ConnectorCore\Dto\Job;

interface AdminNotifier
{
    /** Tells the administrator that a job is stopped until someone acts. */
    public function jobFailed(Job $job, string $error): void;
}
