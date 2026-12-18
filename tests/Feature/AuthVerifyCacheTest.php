<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The verify cache in AuthTokenStoreScopeMiddleware (as in ScreensPizza): a definite
 * pizzasys answer is reused for cache_ttl seconds for the same token, method, path and
 * store context; "unavailable" is never kept.
 */
class AuthVerifyCacheTest extends TestCase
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
            'services.auth_server.retries' => 0,
            'services.auth_server.cooldown_seconds' => 0,
            'services.auth_server.cache_ttl' => 30,
        ]);

        User::query()->create(['id' => 7, 'name' => 'User 7', 'email' => 'u7@example.com']);
    }

    private function allowed(): array
    {
        return ['active' => true, 'user' => ['id' => 7], 'ext' => ['authorized' => true]];
    }

    private function ask(string $token = 'token-a', string $path = '/api/v1/break-types')
    {
        return $this->getJson($path, ['Authorization' => "Bearer {$token}"]);
    }

    public function test_the_same_request_is_answered_from_the_cache(): void
    {
        Http::fake(['auth.test/*' => Http::response($this->allowed())]);

        $this->ask()->assertOk();
        $this->ask()->assertOk();

        Http::assertSentCount(1);
    }

    public function test_a_refusal_is_kept_too(): void
    {
        Http::fake(['auth.test/*' => Http::response(['active' => false])]);

        $this->ask()->assertStatus(401);
        $this->ask()->assertStatus(401);

        Http::assertSentCount(1);
    }

    public function test_another_token_or_path_asks_again(): void
    {
        Http::fake(['auth.test/*' => Http::response($this->allowed())]);

        $this->ask('token-a')->assertOk();
        $this->ask('token-b')->assertOk();
        $this->ask('token-a', '/api/v1/break-settings')->assertOk();

        Http::assertSentCount(3);
    }

    public function test_the_answer_expires_after_the_ttl(): void
    {
        Http::fake(['auth.test/*' => Http::response($this->allowed())]);

        $this->ask()->assertOk();
        $this->travel(31)->seconds();
        $this->ask()->assertOk();

        Http::assertSentCount(2);
    }

    public function test_unavailable_is_never_kept(): void
    {
        Http::fake(['auth.test/*' => Http::response('', 503)]);

        $this->ask()->assertStatus(503);
        $this->ask()->assertStatus(503);

        Http::assertSentCount(2);
    }

    public function test_a_ttl_of_zero_turns_it_off(): void
    {
        config(['services.auth_server.cache_ttl' => 0]);
        Http::fake(['auth.test/*' => Http::response($this->allowed())]);

        $this->ask()->assertOk();
        $this->ask()->assertOk();

        Http::assertSentCount(2);
    }

    public function test_a_broken_cache_falls_back_to_asking_pizzasys(): void
    {
        Cache::shouldReceive('get')->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('put')->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('has')->andReturn(false);
        Cache::shouldReceive('add')->andReturn(true);
        Cache::shouldReceive('forget')->andReturn(true);
        Http::fake(['auth.test/*' => Http::response(['active' => false])]);

        $this->ask()->assertStatus(401);
    }
}
