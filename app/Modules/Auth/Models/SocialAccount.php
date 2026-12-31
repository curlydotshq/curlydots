<?php

namespace App\Modules\Auth\Models;

use App\Models\User;
use App\Modules\Auth\Enums\SocialProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $user_id
 * @property SocialProvider $provider
 * @property string $provider_user_id
 * @property User $user
 */
class SocialAccount extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'provider',
        'provider_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => SocialProvider::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
