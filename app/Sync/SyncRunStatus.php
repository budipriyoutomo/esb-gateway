<?php

namespace App\Sync;

enum SyncRunStatus: string
{
    case Running = 'running';
    case Finished = 'finished';
    case Stopped = 'stopped';
}
