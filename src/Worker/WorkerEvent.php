<?php

declare(strict_types=1);

namespace Spooled\Worker;

/**
 * Worker event types.
 */
enum WorkerEvent: string
{
    case STARTED = 'started';
    case STOPPED = 'stopped';
    case ERROR = 'error';
    case JOB_CLAIMED = 'job:claimed';
    case JOB_STARTED = 'job:started';
    case JOB_COMPLETED = 'job:completed';
    case JOB_FAILED = 'job:failed';
    case JOB_TIMEOUT = 'job:timeout';
}
