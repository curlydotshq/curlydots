<?php

namespace App\Modules\Auth\Data;

use App\Models\User;
use Spatie\LaravelData\Resource;

class AuthenticatedUserData extends Resource
{
    public function __construct(
        public int $id,
        public string $public_id,
        public string $name,
        public string $email,
        public ?string $email_verified_at,
        public ?string $two_factor_confirmed_at,
        public ?string $created_at,
        public ?string $updated_at,
        public bool $is_superadmin,
        public bool $billing_enabled,
        public bool $has_password,
        public bool $translation_qa_emails,
    ) {}

    public static function fromModel(User $user): self
    {
        $emailVerifiedAt = $user->email_verified_at === null ? null : (string) $user->email_verified_at;
        $twoFactorConfirmedAt = $user->two_factor_confirmed_at === null ? null : (string) $user->two_factor_confirmed_at;
        $createdAt = $user->created_at === null ? null : (string) $user->created_at;
        $updatedAt = $user->updated_at === null ? null : (string) $user->updated_at;

        return new self(
            id: $user->id,
            public_id: (string) $user->public_id,
            name: $user->name,
            email: $user->email,
            email_verified_at: $emailVerifiedAt,
            two_factor_confirmed_at: $twoFactorConfirmedAt,
            created_at: $createdAt,
            updated_at: $updatedAt,
            is_superadmin: $user->isSuperadmin(),
            billing_enabled: (bool) config('billing.enabled'),
            has_password: $user->password !== null,
            translation_qa_emails: (bool) $user->translation_qa_emails,
        );
    }
}
