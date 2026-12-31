<?php

namespace App\Modules\Billing\Services;

use App\Models\Team;
use App\Models\User;
use App\Modules\Billing\Enums\CreditTransactionType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StarterCreditClaims
{
    /**
     * Called inside the ledger transaction. A conflict must roll back all
     * keys, including on PostgreSQL where a failed insert aborts its savepoint.
     */
    public function claim(Team $team, User $owner): bool
    {
        $keys = $this->keys($team, $owner);

        try {
            return DB::transaction(fn (): bool => DB::table('starter_credit_claims')->insert($keys));
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * Whether a claim for this team, owner or email address would be refused.
     */
    public function isClaimed(?Team $team, User $owner): bool
    {
        return DB::table('starter_credit_claims')
            ->whereIn('fingerprint', array_column($this->keys($team, $owner), 'fingerprint'))
            ->exists();
    }

    /**
     * Import every historical grant before issuing any new ones, even expired
     * grants and duplicates. Never reattribute a recorded team on email change.
     */
    public function importExisting(): void
    {
        $teams = Team::query()
            ->whereHas('creditTransactions', fn ($query) => $query->where('type', CreditTransactionType::StarterGrant))
            ->with(['users' => fn ($query) => $query->wherePivot('role', 'owner')->orderBy('team_user.id')]);

        foreach ($teams->lazyById() as $team) {
            $owner = $team->users->first();
            if ($owner === null) {
                continue;
            }

            $keys = $this->keys($team, $owner);
            if (! DB::table('starter_credit_claims')->where($keys[0])->exists()) {
                DB::table('starter_credit_claims')->insertOrIgnore($keys);
            }
        }
    }

    /** @return list<array{fingerprint: string}> */
    private function keys(?Team $team, User $owner): array
    {
        $email = Str::lower(trim($owner->email));
        $domain = Str::afterLast($email, '@');
        $local = Str::before(trim(Str::beforeLast($email, '@'), '"'), '+');
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        $key = (string) config('billing.starter_claim_key');
        if (strlen($key) < 32) {
            if (config('app.env') === 'production') {
                throw new \RuntimeException('Set a stable BILLING_STARTER_CLAIM_KEY before granting starter credits.');
            }
            $key = app('encrypter')->getKey();
        }

        $keys = [];
        $identities = ["owner:{$owner->id}", "email:{$local}@{$domain}"];
        foreach ($team === null ? $identities : ["team:{$team->id}", ...$identities] as $identity) {
            $keys[] = ['fingerprint' => hash_hmac('sha256', 'starter-credit:'.$identity, $key)];
        }

        return $keys;
    }
}
