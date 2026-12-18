<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * When pizzasys cannot judge a token, the caller gets a 503 - never a 401,
 * which the dashboard treats as "log out".
 */
class AuthServerUnavailableTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.auth_server.base_url' => 'http://auth.test',
            'services.auth_server.verify_path' => '/api/v1/auth/token-verify',
            'services.auth_server.service_name' => 'Toolbox',
            'services.auth_server.call_token' => 'service-token',
            'services.auth_server.retries' => 1,
            'services.auth_server.retry_ms' => 0,
        ]);

        Http::preventStrayRequests();
    }

    private function probe()
    {
        return $this->getJson('/api/v1/break-types', ['Authorization' => 'Bearer 1|test-token']);
    }

    public function test_a_rate_limited_auth_server_is_a_503_and_is_not_retried(): void
    {
        Http::fake(['auth.test/*' => Http::response(['message' => 'Too Many Attempts.'], 429)]);

        $this->probe()->assertStatus(503)->assertHeader('Retry-After', '5');

        Http::assertSentCount(1);
    }

    public function test_a_failing_auth_server_is_a_503(): void
    {
        Http::fake(['auth.test/*' => Http::response('', 500)]);

        $this->probe()->assertStatus(503);
    }

    public function test_an_unreachable_auth_server_is_a_503(): void
    {
        Http::fake(['auth.test/*' => fn () => throw new ConnectionException('refused')]);

        $this->probe()->assertStatus(503);
    }

    public function test_after_a_failure_the_breaker_answers_503_without_calling_pizzasys(): void
    {
        config(['services.auth_server.cooldown_seconds' => 5]);
        Http::fake(['auth.test/*' => Http::response('', 503)]);

        $this->probe()->assertStatus(503);
        $sent = count(Http::recorded());
        $this->assertGreaterThan(0, $sent);

        $this->probe()->assertStatus(503)->assertHeader('Retry-After', '5');
        $this->probe()->assertStatus(503);

        $this->assertCount($sent, Http::recorded());
    }

    public function test_a_429_answers_that_call_only_and_does_not_trip_the_breaker(): void
    {
        config(['services.auth_server.cooldown_seconds' => 5]);
        Http::fake(['auth.test/*' => Http::response(['message' => 'Too Many Attempts.'], 429)]);

        $this->probe()->assertStatus(503);
        $this->assertFalse(Cache::has('auth-server:unavailable'));

        // The next call (another user, say) goes to pizzasys again.
        $this->probe()->assertStatus(503);
        $this->assertCount(2, Http::recorded());
    }

    public function test_a_500_trips_the_breaker(): void
    {
        config(['services.auth_server.cooldown_seconds' => 5, 'services.auth_server.retries' => 0]);
        Http::fake(['auth.test/*' => Http::response('', 500)]);

        $this->probe()->assertStatus(503);

        $this->assertTrue(Cache::has('auth-server:unavailable'));
    }

    public function test_the_breaker_closes_after_the_cooldown(): void
    {
        config(['services.auth_server.cooldown_seconds' => 5]);
        $healthy = false;
        Http::fake(['auth.test/*' => function () use (&$healthy) { return $healthy ? Http::response(['active' => false]) : Http::response('', 503); }]);

        $this->probe()->assertStatus(503);
        $sent = count(Http::recorded());

        $this->travel(4)->seconds();
        $this->probe()->assertStatus(503);
        $this->assertCount($sent, Http::recorded());

        $this->travel(2)->seconds();
        $healthy = true;
        $this->probe()->assertStatus(401);
        $this->assertCount($sent + 1, Http::recorded());
    }

    public function test_only_unavailable_is_remembered_never_an_auth_answer(): void
    {
        Http::fake(['auth.test/*' => Http::response(['active' => false])]);

        $this->probe()->assertStatus(401);
        $this->probe()->assertStatus(401);

        $this->assertCount(2, Http::recorded());
        $this->assertFalse(Cache::has('auth-server:unavailable'));
    }

    public function test_a_cooldown_of_zero_turns_the_breaker_off(): void
    {
        config(['services.auth_server.cooldown_seconds' => 0]);
        Http::fake(['auth.test/*' => Http::response('', 503)]);

        $this->probe()->assertStatus(503);
        $sent = count(Http::recorded());
        $this->probe()->assertStatus(503);

        $this->assertGreaterThan($sent, count(Http::recorded()));
    }

    public function test_a_broken_cache_never_breaks_auth(): void
    {
        Cache::shouldReceive('has')->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('put')->andThrow(new \RuntimeException('redis down'));
        Http::fake(['auth.test/*' => Http::response(['active' => false])]);

        $this->probe()->assertStatus(401);
    }

    public function test_a_token_pizzasys_rejects_is_still_a_401(): void
    {
        Http::fake(['auth.test/*' => Http::response(['active' => false])]);

        $this->probe()->assertStatus(401);
    }

    public function test_a_tripping_failure_sets_the_cooldown_and_the_suspect_flag(): void
    {
        config(['services.auth_server.cooldown_seconds' => 5, 'services.auth_server.retries' => 0]);
        Http::fake(['auth.test/*' => Http::response('', 500)]);

        $this->probe()->assertStatus(503);

        $this->assertTrue(Cache::has('auth-server:unavailable'));
        $this->assertTrue(Cache::has('auth-server:suspect'));
    }

    public function test_while_suspect_only_the_request_holding_the_probe_calls_pizzasys(): void
    {
        config(['services.auth_server.cooldown_seconds' => 5, 'services.auth_server.retries' => 0]);
        Http::fake(['auth.test/*' => Http::response('', 500)]);

        $this->probe()->assertStatus(503);
        $this->travel(6)->seconds(); // cooldown over, still suspect
        $this->assertFalse(Cache::has('auth-server:unavailable'));
        $this->assertTrue(Cache::has('auth-server:suspect'));
        $sent = count(Http::recorded());

        // Someone else is already probing: this one is answered at once.
        Cache::put('auth-server:probe', 1, 10);
        $this->probe()->assertStatus(503);
        $this->assertCount($sent, Http::recorded());
    }

    public function test_the_probe_makes_one_attempt_with_no_retry_and_two_requests_cause_one_call(): void
    {
        config(['services.auth_server.cooldown_seconds' => 5, 'services.auth_server.retries' => 3]);
        Cache::put('auth-server:suspect', true, 60);
        Http::fake(['auth.test/*' => Http::response('', 500)]);

        $this->probe()->assertStatus(503); // the probe: one attempt despite retries=3
        $this->assertCount(1, Http::recorded());

        // Its failure re-armed the cooldown, so the second request never calls out.
        $this->probe()->assertStatus(503);
        $this->assertCount(1, Http::recorded());
    }

    public function test_a_successful_probe_clears_suspect_and_the_next_calls_go_through(): void
    {
        config(['services.auth_server.cooldown_seconds' => 5]);
        Cache::put('auth-server:suspect', true, 60);
        Http::fake(['auth.test/*' => Http::response(['active' => false])]);

        $this->probe()->assertStatus(401);

        $this->assertFalse(Cache::has('auth-server:suspect'));
        $this->assertFalse(Cache::has('auth-server:probe'));

        $this->probe()->assertStatus(401);
        $this->probe()->assertStatus(401);
        $this->assertCount(3, Http::recorded());
    }

    public function test_a_failed_probe_rearms_the_cooldown_and_releases_the_probe_key(): void
    {
        config(['services.auth_server.cooldown_seconds' => 5]);
        Cache::put('auth-server:suspect', true, 60);
        Http::fake(['auth.test/*' => Http::response('', 503)]);

        $this->probe()->assertStatus(503);

        $this->assertTrue(Cache::has('auth-server:unavailable'));
        $this->assertTrue(Cache::has('auth-server:suspect'));
        $this->assertFalse(Cache::has('auth-server:probe'));
        $this->assertCount(1, Http::recorded());

        $this->travel(6)->seconds();
        $this->probe()->assertStatus(503); // the next probe, not a flood
        $this->assertCount(2, Http::recorded());
    }

    public function test_a_429_during_a_probe_does_not_trip_the_breaker(): void
    {
        config(['services.auth_server.cooldown_seconds' => 5]);
        Cache::put('auth-server:suspect', true, 60);
        Http::fake(['auth.test/*' => Http::response(['message' => 'Too Many Attempts.'], 429)]);

        $this->probe()->assertStatus(503);

        $this->assertFalse(Cache::has('auth-server:unavailable'));
        $this->assertFalse(Cache::has('auth-server:probe'));
        $this->assertCount(1, Http::recorded());
    }

    public function test_a_cooldown_of_zero_never_sets_suspect(): void
    {
        config(['services.auth_server.cooldown_seconds' => 0]);
        Http::fake(['auth.test/*' => Http::response('', 503)]);

        $this->probe()->assertStatus(503);

        $this->assertFalse(Cache::has('auth-server:suspect'));
    }
}
