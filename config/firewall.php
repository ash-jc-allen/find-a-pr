<?php

declare(strict_types=1);

return [
    'ip_check_secret' => env('IP_CHECK_SECRET'),

    /**
     * Block after more than this many combined 403/404 responses per IP.
     */
    'max_error_responses' => env('FIREWALL_MAX_ERROR_RESPONSES', 10),

    /**
     * Count responses in a fixed window, in seconds, starting with the first error.
     */
    'error_response_window_seconds' => env('FIREWALL_ERROR_RESPONSE_WINDOW_SECONDS', 60),

    /**
     * The number of minutes to block an IP after it exceeds the response limit.
     */
    'error_response_block_minutes' => env('FIREWALL_ERROR_RESPONSE_BLOCK_MINUTES', 30),
];
