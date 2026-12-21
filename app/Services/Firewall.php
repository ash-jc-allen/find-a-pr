<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\IpBlockedException;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final readonly class Firewall
{
    public function __construct(
        #[Config('firewall.max_error_responses')] private int $maxErrorResponses,
        #[Config('firewall.error_response_window_seconds')] private int $errorResponseWindowSeconds,
        #[Config('firewall.error_response_block_minutes')] private int $errorResponseBlockMinutes,
    ) {
    }

    public function isBlocked(string $ip): bool
    {
        return Cache::has($this->cacheKey($ip));
    }

    public function block(string $ip, Throwable $exception, int $blockMinutes = 30): void
    {
        Cache::add($this->cacheKey($ip), true, now()->addMinutes($blockMinutes));

        report(new IpBlockedException($ip, $exception, $blockMinutes));
    }

    public function recordErrorResponse(string $ip, int $statusCode): void
    {
        if (! in_array($statusCode, [403, 404], true) || $this->isBlocked($ip)) {
            return;
        }

        $key = $this->rateLimiterKey($ip);

        if (RateLimiter::hit($key, decaySeconds: $this->errorResponseWindowSeconds) > $this->maxErrorResponses) {
            RateLimiter::clear($key);

            $this->block($ip, new HttpException($statusCode, 'Too many 403/404 responses.'), $this->errorResponseBlockMinutes);
        }
    }

    private function cacheKey(string $ip): string
    {
        return 'firewall:blocked:'.hash('sha256', $ip);
    }

    private function rateLimiterKey(string $ip): string
    {
        return 'firewall:error-responses:'.hash('sha256', $ip);
    }
}
