<?php

namespace Tests\Feature\Courses;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The 21 approved endpoints - exactly these, no more - and who guards each.
 *
 * Toolbox does not check `manage courses` / `view course reports` itself:
 * pizzasys does, per route (ToolboxAuthRulesSeeder, tested in pizzasys'
 * AuthRulesSeederTest). What Toolbox must guarantee is that every one of these
 * routes ASKS pizzasys (auth.token.store) - except the video stream, which a
 * <video> tag reaches without a token and is guarded by its signature.
 */
class CourseRouteMatrixTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    /** method path => the pizzasys permission its rule names (null = sign-in only). */
    private const MATRIX = [
        'GET api/v1/courses' => 'manage courses | view course reports',
        'POST api/v1/courses' => 'manage courses',
        'GET api/v1/courses/{courseId}' => 'manage courses',
        'POST api/v1/courses/{courseId}' => 'manage courses',
        'POST api/v1/courses/{courseId}/lessons' => 'manage courses',
        'POST api/v1/courses/{courseId}/lessons/{lessonId}' => 'manage courses',
        'DELETE api/v1/courses/{courseId}/lessons/{lessonId}' => 'manage courses',
        'POST api/v1/courses/{courseId}/lessons/{lessonId}/transcode' => 'manage courses',
        'GET api/v1/course-types' => 'manage courses | view course reports',
        'POST api/v1/course-types' => 'manage courses',
        'POST api/v1/course-types/{id}' => 'manage courses',
        'DELETE api/v1/course-types/{id}' => 'manage courses',
        'POST api/v1/media/video/uploads' => 'manage courses',
        'POST api/v1/media/video/uploads/{uploadUuid}/chunks/{chunkIndex}' => 'manage courses',
        'DELETE api/v1/media/video/uploads/{uploadUuid}' => 'manage courses',
        'GET api/v1/course-audience' => 'manage courses | view course reports',
        'POST api/v1/courses/{courseId}/assignments' => 'manage courses',
        'POST api/v1/course-enrollments/{enrollmentId}' => 'manage courses',
        'DELETE api/v1/course-enrollments/{enrollmentId}' => 'manage courses',
        'GET api/v1/course-reports/{courseId}' => 'view course reports',
        'GET api/v1/course-reports/{courseId}/people/{userId}' => 'view course reports',
        'GET api/v1/course-reports/{courseId}/export' => 'view course reports',
        'GET api/v1/course-people/{userId}' => 'view course reports',
        'GET api/v1/course-learning' => null,
        'GET api/v1/course-learning/{courseId}' => null,
        'GET api/v1/course-library' => null,
        'POST api/v1/course-library/{courseId}/start' => null,
        'POST api/v1/lessons/{lessonId}/progress' => null,
        'POST api/v1/lessons/{lessonId}/quiz-attempts' => null,
        'GET api/media/course-videos/{videoId}' => 'signed URL',
        // The transcoding server's callback: the secret in its URL + our project key.
        'POST api/transcode/course-videos/{secret}' => 'callback secret',
    ];

    /**
     * @return array<string, RoutingRoute>
     */
    private function courseRoutes(): array
    {
        $routes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('#^api/(v1/(courses|course-|lessons/|media/video/)|media/course-videos|transcode/course-videos)#', $uri)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes["{$method} {$uri}"] = $route;
            }
        }

        return $routes;
    }

    public function test_exactly_the_31_approved_endpoints_exist(): void
    {
        $actual = array_keys($this->courseRoutes());
        sort($actual);
        $expected = array_keys(self::MATRIX);
        sort($expected);

        $this->assertSame($expected, $actual);
        $this->assertCount(31, $actual);
    }

    public function test_every_route_asks_pizzasys_except_the_signed_stream(): void
    {
        foreach ($this->courseRoutes() as $key => $route) {
            $middleware = $route->gatherMiddleware();

            if (self::MATRIX[$key] === 'signed URL') {
                $this->assertNotContains('auth.token.store', $middleware, $key);
                $this->assertContains('signed:relative', $middleware, $key);
            } elseif (self::MATRIX[$key] === 'callback secret') {
                $this->assertNotContains('auth.token.store', $middleware, $key);
            } else {
                $this->assertContains('auth.token.store', $middleware, $key);
            }

            $this->assertNotEmpty($route->getName(), "{$key} is named (house rule)");
        }
    }

    public function test_when_pizzasys_says_no_every_protected_route_is_refused(): void
    {
        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);
        $this->tokenAuthorized = false;

        foreach (array_keys(self::MATRIX) as $key) {
            if (in_array(self::MATRIX[$key], ['signed URL', 'callback secret'], true)) {
                continue;
            }
            [$method, $uri] = explode(' ', $key, 2);
            $url = '/'.preg_replace(['/\{uploadUuid\}/', '/\{[a-zA-Z]+\}/'], ['2f6a1c3e-9b7d-4e2a-8c1f-5d3b7a9e0c42', '1'], $uri);

            $this->json($method, $url, [], $this->headers())->assertForbidden();
        }
    }

    public function test_the_decisions_that_mean_no_route(): void
    {
        $routes = $this->courseRoutes();

        // Courses are archived, never deleted.
        $this->assertArrayNotHasKey('DELETE api/v1/courses/{courseId}', $routes);
        // A learner never marks anything complete: completion is computed.
        foreach (array_keys($routes) as $key) {
            $this->assertStringNotContainsString('complete', $key);
        }
        // The upload is start / chunk / cancel: the last chunk assembles, so no "complete" route.
        $this->assertSame(3, count(array_filter(array_keys($routes), fn ($k) => str_contains($k, 'media/video/uploads'))));
        // Nothing is left under "my/".
        foreach (array_keys($routes) as $key) {
            $this->assertStringNotContainsString('/my/', $key);
        }
    }
}
