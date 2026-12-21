<?php

use AshAllenDesign\ConfigValidator\Services\Rule;

return [
    Rule::make('ip_check_secret')->rules(['required', 'string']),
    Rule::make('max_error_responses')->rules(['required', 'integer', 'min:1']),
    Rule::make('error_response_window_seconds')->rules(['required', 'integer', 'min:1']),
    Rule::make('error_response_block_minutes')->rules(['required', 'integer', 'min:1']),
];
