<?php

namespace App\Modules\Auth\Services;

use GuzzleHttp\RequestOptions;
use Laravel\Socialite\Two\GithubProvider as SocialiteGithubProvider;

/**
 * Socialite hides failures of GitHub's email endpoint, which would look like an account
 * without a verified email. This version lets them through.
 */
class GitHubProvider extends SocialiteGithubProvider
{
    /**
     * @param  string  $token
     */
    protected function getEmailByToken($token): ?string
    {
        $response = $this->getHttpClient()->get('https://api.github.com/user/emails', [
            RequestOptions::HEADERS => $this->getRequestOptions($token)[RequestOptions::HEADERS],
        ]);

        /** @var list<array{email: string, primary: bool, verified: bool}> $emails */
        $emails = json_decode((string) $response->getBody(), true);

        foreach ($emails as $email) {
            if ($email['primary'] && $email['verified']) {
                return $email['email'];
            }
        }

        return null;
    }
}
