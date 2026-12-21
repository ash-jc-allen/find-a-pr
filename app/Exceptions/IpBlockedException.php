<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;
use Throwable;

final class IpBlockedException extends Exception
{
    public function __construct(private readonly string $ip, Throwable $previous, int $blockMinutes = 30)
    {
        parent::__construct('Firewall blocked IP '.$ip.' for '.$blockMinutes.' minutes.', 0, $previous);
    }

    public function context(): array
    {
        return ['ip' => $this->ip, 'trigger' => $this->getPrevious()::class];
    }
}
