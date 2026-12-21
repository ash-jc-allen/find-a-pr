<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\IpBlockedException;
use App\Http\Middleware\EnforceFirewall;
use App\Services\Firewall;
use AshAllenDesign\ConfigValidator\Services\ConfigValidator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Livewire\Exceptions\ComponentNotFoundException;
use Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class FirewallTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'features.enable_firewall' => true,
            'firewall.ip_check_secret' => 'test-secret',
            'firewall.max_error_responses' => 2,
            'firewall.error_response_window_seconds' => 60,
            'firewall.error_response_block_minutes' => 3,
        ]);

        Cache::flush();
        Exceptions::fake([IpBlockedException::class]);
        $this->freezeTime();

        Route::get('/firewall-test/ok', static fn () => response('OK'));
        Route::get('/firewall-test/forbidden', static fn () => abort(403));
        Route::get('/firewall-test/missing', static fn () => abort(404));
        Route::get('/firewall-test/response', static fn () => response('', 404));
        Route::get('/firewall-test/error', static fn () => response('', 500));
    }

    #[Test]
    public function blocks_only_after_the_combined_error_limit_is_exceeded(): void
    {
        $firewall = app(Firewall::class);

        $this->get('/firewall-test/forbidden')->assertForbidden();
        $this->get('/firewall-test/missing')->assertNotFound();

        self::assertFalse($firewall->isBlocked('127.0.0.1'));

        $this->get('/firewall-test/ok')->assertOk();
        $this->get('/firewall-test/error')->assertStatus(500);
        self::assertFalse($firewall->isBlocked('127.0.0.1'));

        $this->get('/firewall-test/response')->assertNotFound();
        self::assertTrue($firewall->isBlocked('127.0.0.1'));

        Exceptions::assertReported(static fn (IpBlockedException $exception): bool =>
            $exception->getMessage() === 'Firewall blocked IP 127.0.0.1 for 3 minutes.'
        );

        $this->get('/firewall-test/ok')->assertNotFound();

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->get('/firewall-test/ok')->assertOk();
    }

    #[Test]
    public function resets_the_fixed_window_after_the_configured_duration(): void
    {
        $this->get('/firewall-test/missing');
        $this->travel(30)->seconds();

        $this->get('/firewall-test/missing');
        $this->travel(30)->seconds();

        $this->get('/firewall-test/missing');
        self::assertFalse(app(Firewall::class)->isBlocked('127.0.0.1'));

        $this->travel(1)->seconds();
        $this->get('/firewall-test/missing');
        self::assertFalse(app(Firewall::class)->isBlocked('127.0.0.1'));

        $this->get('/firewall-test/missing');
        self::assertTrue(app(Firewall::class)->isBlocked('127.0.0.1'));
    }

    #[Test]
    public function counts_not_found_responses_for_unmatched_routes(): void
    {
        $this->get('/firewall-test/no-route')->assertNotFound();
        $this->get('/firewall-test/no-route')->assertNotFound();
        self::assertFalse(app(Firewall::class)->isBlocked('127.0.0.1'));

        $this->get('/firewall-test/no-route')->assertNotFound();
        $this->get('/firewall-test/ok')->assertNotFound();
    }

    #[Test]
    public function the_block_expires_without_being_extended_and_resets_the_count(): void
    {
        // Keep the counting window longer than the ban to verify the reset.
        config(['firewall.error_response_window_seconds' => 600]);

        $this->get('/firewall-test/missing');
        $this->get('/firewall-test/missing');
        $this->get('/firewall-test/missing');

        $this->travel(2)->minutes();
        $this->get('/firewall-test/ok')->assertNotFound();
        $this->get('/firewall-test/missing')->assertNotFound();

        Exceptions::assertReportedCount(1);

        self::assertSame(0, RateLimiter::attempts('firewall:error-responses:'.hash('sha256', '127.0.0.1')));

        $this->travel(1)->minutes();
        $this->get('/firewall-test/ok')->assertOk();

        $this->get('/firewall-test/missing');
        $this->get('/firewall-test/missing');
        self::assertFalse(app(Firewall::class)->isBlocked('127.0.0.1'));

        $this->get('/firewall-test/missing');
        self::assertTrue(app(Firewall::class)->isBlocked('127.0.0.1'));
    }

    #[Test]
    public function does_not_track_responses_when_disabled(): void
    {
        config(['features.enable_firewall' => false]);

        for ($i = 0; $i < 3; $i++) {
            $this->get('/firewall-test/missing');
        }

        self::assertFalse(app(Firewall::class)->isBlocked('127.0.0.1'));
        self::assertSame(0, RateLimiter::attempts('firewall:error-responses:'.hash('sha256', '127.0.0.1')));

        Exceptions::assertNothingReported();
    }

    #[Test]
    public function allows_previously_blocked_ips_when_disabled(): void
    {
        app(Firewall::class)->block('127.0.0.1', new \RuntimeException('Suspicious request'));
        config(['features.enable_firewall' => false]);

        $this->get('/firewall-test/ok')->assertOk();
    }

    #[Test]
    public function allows_requests_without_an_ip_and_does_not_track_them(): void
    {
        $middleware = app(EnforceFirewall::class);
        $request = new Request();
        self::assertNull($request->ip());
        $response = new Response('Allowed without an IP', 404);

        self::assertSame($response, $middleware->handle($request, static fn () => $response));
        $middleware->terminate($request, $response);

        self::assertSame(0, RateLimiter::attempts('firewall:error-responses:'.hash('sha256', '')));
        Exceptions::assertNothingReported();
    }

    #[Test]
    #[DataProvider('errorResponses')]
    public function each_error_status_can_trigger_a_block(int $status, bool $throwException): void
    {
        Route::get('/firewall-test/status', static fn () => $throwException ? abort($status) : response('', $status));

        $this->get('/firewall-test/status')->assertStatus($status);
        $this->get('/firewall-test/status')->assertStatus($status);
        self::assertFalse(app(Firewall::class)->isBlocked('127.0.0.1'));
        $this->get('/firewall-test/status')->assertStatus($status);
        self::assertTrue(app(Firewall::class)->isBlocked('127.0.0.1'));
    }

    public static function errorResponses(): iterable
    {
        yield 'returned 403' => [403, false];
        yield 'thrown 403' => [403, true];
        yield 'returned 404' => [404, false];
        yield 'thrown 404' => [404, true];
    }

    #[Test]
    #[DataProvider('ignoredStatuses')]
    public function other_statuses_do_not_consume_the_error_allowance(int $status): void
    {
        Route::get('/firewall-test/ignored', static fn () => response('', $status));

        for ($i = 0; $i < 3; $i++) {
            $this->get('/firewall-test/ignored')->assertStatus($status);
        }

        self::assertFalse(app(Firewall::class)->isBlocked('127.0.0.1'));
        self::assertSame(0, RateLimiter::attempts('firewall:error-responses:'.hash('sha256', '127.0.0.1')));
        Exceptions::assertNothingReported();

        $this->get('/firewall-test/missing');
        $this->get('/firewall-test/missing');
        self::assertFalse(app(Firewall::class)->isBlocked('127.0.0.1'));
    }

    public static function ignoredStatuses(): iterable
    {
        foreach ([200, 204, 301, 302, 400, 401, 405, 419, 422, 429, 500, 503] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[Test]
    public function counts_errors_separately_for_each_ip(): void
    {
        $this->get('/firewall-test/missing');
        $this->get('/firewall-test/missing');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get('/firewall-test/missing');
        self::assertFalse(app(Firewall::class)->isBlocked('192.0.2.1'));

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('/firewall-test/missing');
        self::assertTrue(app(Firewall::class)->isBlocked('127.0.0.1'));
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get('/firewall-test/missing');
        self::assertFalse(app(Firewall::class)->isBlocked('192.0.2.1'));
        $this->get('/firewall-test/missing');
        self::assertTrue(app(Firewall::class)->isBlocked('192.0.2.1'));
    }

    #[Test]
    public function reports_the_ip_status_and_configured_block_duration(): void
    {
        $this->get('/firewall-test/forbidden');
        $this->get('/firewall-test/missing');
        $this->get('/firewall-test/forbidden');

        Exceptions::assertReportedCount(1);

        Exceptions::assertReported(static fn (IpBlockedException $exception): bool =>
            $exception->context() === ['ip' => '127.0.0.1', 'trigger' => HttpException::class]
            && $exception->getPrevious()->getStatusCode() === 403
            && $exception->getMessage() === 'Firewall blocked IP 127.0.0.1 for 3 minutes.'
        );
    }

    #[Test]
    public function repeated_blocks_do_not_extend_an_existing_ban(): void
    {
        $firewall = app(Firewall::class);
        $firewall->block('192.0.2.1', new \RuntimeException('First trigger'), 3);
        $this->travel(2)->minutes();
        $firewall->block('192.0.2.1', new \RuntimeException('Second trigger'), 30);
        $this->travel(1)->minutes();

        self::assertFalse($firewall->isBlocked('192.0.2.1'));
    }

    #[Test]
    #[DataProvider('blockableExceptions')]
    public function the_exception_handler_still_blocks_suspicious_requests(string $exceptionClass): void
    {
        $exception = $this->blockableException($exceptionClass);
        $this->app->instance('request', Request::create('/', server: ['REMOTE_ADDR' => '192.0.2.1']));

        // Exercise the real handler while keeping exception reporting local to this test.
        Exceptions::handler()->reportable(static fn (\Throwable $exception) => false);
        Exceptions::handler()->report($exception);

        self::assertTrue(app(Firewall::class)->isBlocked('192.0.2.1'));
        Exceptions::assertReported(static fn (IpBlockedException $reported): bool => $reported->getPrevious() === $exception);
        $this->travel(30)->minutes();
        self::assertFalse(app(Firewall::class)->isBlocked('192.0.2.1'));
    }

    public static function blockableExceptions(): iterable
    {
        foreach ([ComponentNotFoundException::class, CannotUpdateLockedPropertyException::class, CorruptComponentPayloadException::class, MissingFileUploadsTraitException::class] as $class) {
            yield $class => [$class];
        }
    }

    private function blockableException(string $exceptionClass): \Throwable
    {
        return match ($exceptionClass) {
            CannotUpdateLockedPropertyException::class => new CannotUpdateLockedPropertyException('locked'),
            MissingFileUploadsTraitException::class => new MissingFileUploadsTraitException(new class {
                public function getName(): string
                {
                    return 'test-component';
                }
            }),
            default => new $exceptionClass(),
        };
    }

    public static function unblockedExceptions(): iterable
    {
        yield 'disabled' => [false, '192.0.2.1', true];
        yield 'no IP' => [true, null, true];
        yield 'unrelated exception' => [true, '192.0.2.1', false];
    }

    #[Test]
    public function accepts_environment_style_integer_strings_and_minimum_values(): void
    {
        config([
            'firewall.max_error_responses' => '1',
            'firewall.error_response_window_seconds' => '1',
            'firewall.error_response_block_minutes' => '1',
        ]);
        self::assertTrue((new ConfigValidator())->run(['firewall']));

        $this->get('/firewall-test/missing');
        self::assertFalse(app(Firewall::class)->isBlocked('127.0.0.1'));

        $this->get('/firewall-test/missing');
        self::assertTrue(app(Firewall::class)->isBlocked('127.0.0.1'));

        $this->travel(1)->minutes();
        $this->get('/firewall-test/ok')->assertOk();
    }

    #[Test]
    #[DataProvider('invalidConfiguration')]
    public function rejects_invalid_configuration(string $key, mixed $value): void
    {
        config(['firewall.'.$key => $value]);
        $validator = (new ConfigValidator())->throwExceptionOnFailure(false);

        self::assertFalse($validator->run(['firewall']));
        self::assertArrayHasKey('firewall.'.$key, $validator->errors());
    }

    public static function invalidConfiguration(): iterable
    {
        foreach (['max_error_responses', 'error_response_window_seconds', 'error_response_block_minutes'] as $key) {
            foreach ([null, '', 0, -1, 1.5, 'invalid', '1.5', [], [1]] as $index => $value) {
                yield $key.'-'.$index => [$key, $value];
            }
        }
    }
}
