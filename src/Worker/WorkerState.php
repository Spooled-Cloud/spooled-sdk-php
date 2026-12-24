<?php

declare(strict_types=1);

namespace Spooled\Worker;

/**
 * Worker state constants.
 */
enum WorkerState: string
{
    case IDLE = 'idle';
    case STARTING = 'starting';
    case RUNNING = 'running';
    case STOPPING = 'stopping';
    case STOPPED = 'stopped';
    case ERROR = 'error';
}
