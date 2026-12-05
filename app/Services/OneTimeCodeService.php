<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CodeVerification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * Issues and verifies short-lived, single-use numeric codes stored in the cache.
 * The caller supplies the full cache key so different flows (login, re-auth)
 * keep their codes separate while sharing one implementation.
 */
class OneTimeCodeService
{
    private const TTL_MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    public function issue(string $key): string
    {
        $code = $this->generate();
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        Cache::put($this->attemptsKey($key), 0, $expiresAt);
        Cache::put($key, ['hash' => Hash::make($code)], $expiresAt);

        return $code;
    }

    /**
     * Does the same hashing work as issue() without storing anything, so a
     * caller can make a request for a code that will not be sent take as long
     * as one that will.
     */
    public function issueDiscarded(): void
    {
        Hash::make($this->generate());
    }

    public function verify(string $key, string $code): CodeVerification
    {
        $entry = Cache::get($key);
        $hash = is_array($entry) && is_string($entry['hash'] ?? null) ? $entry['hash'] : null;

        // Incrementing before the check reserves this attempt atomically, so
        // parallel guesses cannot all see the same count. The entry itself is
        // never rewritten here, which keeps its original expiry.
        $attempts = $hash === null ? false : Cache::increment($this->attemptsKey($key));

        if ($attempts === false || $attempts > self::MAX_ATTEMPTS) {
            $this->forget($key);

            return CodeVerification::Expired;
        }

        if (! Hash::check($code, $hash)) {
            return CodeVerification::Incorrect;
        }

        $this->forget($key);

        return CodeVerification::Valid;
    }

    private function generate(): string
    {
        return (string) random_int(100000, 999999);
    }

    private function forget(string $key): void
    {
        Cache::forget($key);
        Cache::forget($this->attemptsKey($key));
    }

    private function attemptsKey(string $key): string
    {
        return "{$key}:attempts";
    }
}
