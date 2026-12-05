<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Fetches the apps a user may open from Thijssensoftware ID, for the in-app
 * portal / app switcher. Talks to ID's client-credentials endpoint and fails
 * soft: any error yields an empty result so the switcher just shows nothing
 * rather than breaking the page.
 */
class IdPortalClient
{
    private const TOKEN_CACHE_KEY = 'portal-client-token';

    private const FAILURE_TTL_SECONDS = 60;

    /**
     * @return array{apps: list<array{slug: string, name: string, initials: string, accent: string|null, launch_url: string, current: bool}>, categories: list<array{category: string, apps: list<array{slug: string, name: string, initials: string, accent: string|null, launch_url: string, current: bool}>}>}
     */
    public function appsFor(User $user): array
    {
        if (! $this->configured()) {
            return ['apps' => [], 'categories' => []];
        }

        $key = 'portal-apps:v2:'.sha1($user->email);
        $failedKey = $key.':failed';

        $cached = Cache::get($key);

        if (! is_array($cached)) {
            if (Cache::has($failedKey)) {
                return ['apps' => [], 'categories' => []];
            }

            $cached = $this->fetch($user);

            // A failure is remembered only briefly: long enough that an ID outage
            // does not add the timeouts to every page load, short enough that the
            // switcher comes back soon after ID does.
            if ($cached === null) {
                Cache::put($failedKey, true, self::FAILURE_TTL_SECONDS);

                return ['apps' => [], 'categories' => []];
            }

            Cache::put($key, $cached, Config::integer('services.thijssensoftware.portal_cache_ttl', 300));
        }

        /** @var array{applications: list<array{slug: string, name: string, initials: string, accent: string|null, launch_url: string}>, categories: list<array{category: string, apps: list<array{slug: string, name: string, initials: string, accent: string|null, launch_url: string}>}>} $cached */
        $currentSlug = Config::string('services.thijssensoftware.slug');

        return [
            'apps' => $this->withCurrent($cached['applications'], $currentSlug),
            'categories' => array_map(
                fn (array $group): array => [
                    'category' => $group['category'],
                    'apps' => $this->withCurrent($group['apps'], $currentSlug),
                ],
                $cached['categories'],
            ),
        ];
    }

    /**
     * @param  list<array{slug: string, name: string, initials: string, accent: string|null, launch_url: string}>  $apps
     * @return list<array{slug: string, name: string, initials: string, accent: string|null, launch_url: string, current: bool}>
     */
    private function withCurrent(array $apps, string $currentSlug): array
    {
        return array_map(
            fn (array $app): array => [...$app, 'current' => $app['slug'] === $currentSlug],
            $apps,
        );
    }

    /**
     * @return array{applications: list<array{slug: string, name: string, initials: string, accent: string|null, launch_url: string}>, categories: list<array{category: string, apps: list<array{slug: string, name: string, initials: string, accent: string|null, launch_url: string}>}>}|null
     */
    private function fetch(User $user): ?array
    {
        try {
            $token = $this->token();

            if ($token === null) {
                return null;
            }

            $response = Http::withToken($token)
                ->connectTimeout($this->connectTimeout())
                ->timeout($this->timeout())
                ->acceptJson()
                ->asJson()
                ->post($this->url('/api/portal/apps'), ['email' => $user->email]);

            if ($response->failed()) {
                return null;
            }

            /** @var list<array{slug: string, name: string, initials: string, accent: string|null, launch_url: string}> $applications */
            $applications = $response->json('applications', []);

            /** @var list<array{category: string, apps: list<array{slug: string, name: string, initials: string, accent: string|null, launch_url: string}>}> $categories */
            $categories = $response->json('categories', []);

            return ['applications' => $applications, 'categories' => $categories];
        } catch (Throwable) {
            return null;
        }
    }

    private function token(): ?string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);

        if (is_string($cached)) {
            return $cached;
        }

        $response = Http::connectTimeout($this->connectTimeout())
            ->timeout($this->timeout())
            ->acceptJson()
            ->asForm()
            ->post($this->url('/oauth/token'), [
                'grant_type' => 'client_credentials',
                'client_id' => config('services.thijssensoftware.client_id'),
                'client_secret' => config('services.thijssensoftware.client_secret'),
            ]);

        if ($response->failed()) {
            return null;
        }

        $token = $response->json('access_token');
        $expiresIn = $response->json('expires_in');
        $ttl = is_numeric($expiresIn) ? (int) $expiresIn : 600;

        if (! is_string($token)) {
            return null;
        }

        Cache::put(self::TOKEN_CACHE_KEY, $token, max(60, $ttl - 30));

        return $token;
    }

    /**
     * Both portal calls are made inline while a page renders, so a slow ID host
     * must fail fast rather than hold the request open for Guzzle's default.
     */
    private function connectTimeout(): int
    {
        return Config::integer('services.thijssensoftware.portal_connect_timeout', 2);
    }

    private function timeout(): int
    {
        return Config::integer('services.thijssensoftware.portal_timeout', 3);
    }

    private function configured(): bool
    {
        return filled(config('services.thijssensoftware.base_url'))
            && filled(config('services.thijssensoftware.client_id'))
            && filled(config('services.thijssensoftware.client_secret'));
    }

    private function url(string $path): string
    {
        return rtrim(Config::string('services.thijssensoftware.base_url'), '/').$path;
    }
}
