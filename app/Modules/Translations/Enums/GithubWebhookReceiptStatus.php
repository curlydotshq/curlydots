<?php

namespace App\Modules\Translations\Enums;

enum GithubWebhookReceiptStatus: string
{
    case Accepted = 'accepted';
    case Ignored = 'ignored';
    case Rejected = 'rejected';
}
