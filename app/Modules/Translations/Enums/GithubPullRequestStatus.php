<?php

namespace App\Modules\Translations\Enums;

enum GithubPullRequestStatus: string
{
    case Created = 'created';
    case Noop = 'noop';

    public static function fromSandboxPayload(?string $status, ?string $prUrl, int $changedFilesCount): self
    {
        return match (true) {
            $status === self::Noop->value,
            $status === 'no_changes',
            (! is_string($prUrl) || trim($prUrl) === '') && $changedFilesCount === 0 => self::Noop,
            default => self::Created,
        };
    }
}
