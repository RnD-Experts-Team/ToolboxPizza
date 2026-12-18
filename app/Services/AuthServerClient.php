<?php

namespace App\Services;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The one call to pizzasys' token-verify endpoint: "may THIS token do THIS
 * method on THIS path, given this store context?".
 *
 * Shared by the auth middleware (the request being served) and by the ticket
 * queue check (a question about a DIFFERENT path - may the caller list a
 * store's tickets - asked on behalf of the request being served).
 *
 * pizzasys answers 200 for every token it could judge, valid or not. Anything
 * else - a 429, a 5xx, a timeout - means it could not judge, and comes back as
 * ['active' => false, 'unavailable' => true]: callers that only ask "yes or
 * no?" still get "no", and the middleware turns it into a 503 rather than a
 * 401, so a busy auth server does not log people out.
 *
 * Circuit breaker: when pizzasys is failing (a 5xx, a timeout, a connection
 * error, a garbled answer - NOT a 429, which is only this token being busy),
 * that fact (and only that - never a positive or negative auth answer) is
 * remembered for services.auth_server.cooldown_seconds. Until it lapses every verify answers
 * "unavailable" at once without an HTTP call, so a struggling pizzasys is not
 * also hit by every satellite request (plus its retry). The key lives in the
 * cache; a cache that errors is ignored and the call goes ahead.
 *
 * Half-open: a failure also marks pizzasys "suspect" for a minute. While it is
 * suspect and the cooldown has lapsed, exactly ONE request at a time (whoever
 * wins the probe key) calls pizzasys - once, without retry - and the others
 * keep answering "unavailable". A good answer clears the suspicion; a failure
 * re-arms the cooldown. Without this, every request that arrived after each
 * cooldown would pile a worker onto a pizzasys that is still down.
 */
class AuthServerClient
{
    private const UNAVAILABLE_KEY = 'auth-server:unavailable';

    private const SUSPECT_KEY = 'auth-server:suspect';

    private const PROBE_KEY = 'auth-server:probe';

    private const SUSPECT_SECONDS = 60;

    /**
     * @param  array<string, mixed>  $storeContext  {path, query, body, header}
     * @return array<string, mixed>
     */
    public function verify(string $userToken, string $method, string $path, ?string $routeName, array $storeContext): array
    {
        $cfg = (array) config('services.auth_server', []);

        $endpoint = rtrim((string) ($cfg['base_url'] ?? ''), '/').'/'.ltrim((string) ($cfg['verify_path'] ?? ''), '/');
        $retries = (int) ($cfg['retries'] ?? 1);

        $payload = [
            'service' => (string) ($cfg['service_name'] ?? ''),
            'token' => $userToken,
            'method' => strtoupper($method),
            'path' => '/'.ltrim($path, '/'),
            'route_name' => (string) ($routeName ?? ''),
            'store_context' => $storeContext,
        ];

        $unavailable = ['active' => false, 'unavailable' => true];

        $timeout = (int) ($cfg['timeout'] ?? 3);

        if ($this->has(self::UNAVAILABLE_KEY)) {
            return $unavailable;
        }

        // Half-open: only the request holding the probe key goes through.
        $probing = false;
        if ($this->has(self::SUSPECT_KEY)) {
            $claim = $this->claimProbe($timeout * 2 + 2);
            if ($claim === false) {
                return $unavailable;
            }
            if ($claim === true) {
                $probing = true;
                $retries = 0;
            }
        }

        try {
            $http = Http::timeout($timeout)
                ->acceptJson()
                ->withToken((string) ($cfg['call_token'] ?? ''));

            if ($retries > 0) {
                // Never retry a 429: pizzasys is asking us to back off.
                $http = $http->retry(
                    $retries,
                    (int) ($cfg['retry_ms'] ?? 100),
                    fn ($e) => ! ($e instanceof RequestException && $e->response->status() === 429),
                    throw: false,
                );
            }

            $resp = $http->post($endpoint, $payload);

            if (! $resp->ok()) {
                // pizzasys rate-limits per user token: a 429 says one token is
                // too busy, not that pizzasys is struggling. Answer this call
                // only; tripping the breaker would black out every other user.
                if ($resp->serverError()) {
                    $this->trip((int) ($cfg['cooldown_seconds'] ?? 5));
                }

                return $unavailable;
            }

            $data = $resp->json();

            if (! is_array($data)) {
                $this->trip((int) ($cfg['cooldown_seconds'] ?? 5));

                return $unavailable;
            }

            if ($probing) {
                $this->forget(self::SUSPECT_KEY);
            }

            return $data;
        } catch (\Throwable $e) {
            $this->trip((int) ($cfg['cooldown_seconds'] ?? 5));

            return $unavailable;
        } finally {
            if ($probing) {
                $this->forget(self::PROBE_KEY);
            }
        }
    }

    /** A tripping failure: short cooldown, plus a minute of one-probe-at-a-time. */
    private function trip(int $cooldown): void
    {
        if ($cooldown <= 0) {
            return;
        }

        $this->put(self::UNAVAILABLE_KEY, $cooldown);
        $this->put(self::SUSPECT_KEY, self::SUSPECT_SECONDS);
    }

    /**
     * True when this request won the probe, false when another one holds it,
     * null when the cache cannot say (the call then goes ahead as normal).
     */
    private function claimProbe(int $seconds): ?bool
    {
        try {
            return Cache::add(self::PROBE_KEY, 1, now()->addSeconds($seconds));
        } catch (\Throwable) {
            return null;
        }
    }

    // The breaker is an optimisation; a cache that errors must never break auth.

    private function has(string $key): bool
    {
        try {
            return Cache::has($key);
        } catch (\Throwable) {
            return false;
        }
    }

    private function put(string $key, int $seconds): void
    {
        try {
            Cache::put($key, true, now()->addSeconds($seconds));
        } catch (\Throwable) {
        }
    }

    private function forget(string $key): void
    {
        try {
            Cache::forget($key);
        } catch (\Throwable) {
        }
    }
}
