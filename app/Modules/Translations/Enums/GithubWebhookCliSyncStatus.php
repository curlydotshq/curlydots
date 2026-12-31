<?php

namespace App\Modules\Translations\Enums;

enum GithubWebhookCliSyncStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
}
