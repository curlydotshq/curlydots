<?php

namespace App\Modules\Auth\Services;

use App\Enums\ExternalServiceMode;
use App\Modules\Auth\Data\SocialIdentity;
use App\Modules\Auth\Enums\SocialProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Str;
use Laravel\Socialite\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Throwable;
use UnexpectedValueException;

class SocialIdentityClient
{
    private const MAX_RETRIES = 2;

    /**
     * @var (callable(RequestInterface, array<string, mixed>): PromiseInterface)|null
     */
    private $httpHandler;

    public function __construct(?callable $httpHandler = null)
    {
        $this->httpHandler = $httpHandler;
    }

    public function redirect(SocialProvider $provider): RedirectResponse
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            $state = Str::random(40);
            session()->put('state', $state);

            return new RedirectResponse(config("services.{$provider->value}.redirect").'?state='.$state);
        }

        return $this->driver($provider)->redirect();
    }

    /**
     * Read the identity from the provider's callback request.
     */
    public function identity(SocialProvider $provider): SocialIdentity
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            $email = (string) config("external_services.social_login.mock_emails.{$provider->value}");

            return new SocialIdentity($provider, 'mock-'.$email, Str::headline(Str::before($email, '@')), $email);
        }

        $user = $this->driver($provider)->user();
        assert($user instanceof SocialiteUser);
        $email = $user->getEmail();

        if (blank($user->getId())) {
            throw new UnexpectedValueException("The {$provider->value} profile has no id.");
        }

        if ($provider === SocialProvider::Google && ($user->getRaw()['email_verified'] ?? false) !== true) {
            $email = null;
        }

        return new SocialIdentity(
            provider: $provider,
            id: (string) $user->getId(),
            name: Str::limit($user->getName() ?: $user->getNickname() ?: Str::before((string) $email, '@'), 255, ''),
            email: filled($email) ? Str::lower($email) : null,
        );
    }

    private function driver(SocialProvider $provider): AbstractProvider
    {
        $class = match ($provider) {
            SocialProvider::Google => GoogleProvider::class,
            SocialProvider::GitHub => GitHubProvider::class,
        };

        return Socialite::buildProvider($class, (array) config("services.{$provider->value}"))
            ->setHttpClient($this->httpClient());
    }

    private function httpClient(): Client
    {
        $stack = HandlerStack::create($this->httpHandler);
        $stack->push(Middleware::retry(
            fn (int $retries, RequestInterface $request, ?ResponseInterface $response, ?Throwable $exception): bool => $retries < self::MAX_RETRIES
                && ($exception instanceof ConnectException || ($response !== null && $response->getStatusCode() >= 500)),
            fn (int $retries): int => 200 * (2 ** ($retries - 1)),
        ));

        return new Client(['handler' => $stack, 'connect_timeout' => 5, 'timeout' => 10]);
    }
}
