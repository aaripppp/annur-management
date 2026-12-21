<?php

return [
    'check_in_early_minutes' => 120,
    'check_out_deadline_minutes' => 120,

    'late_tolerance_minutes' => [
        'regular' => 0,
        'selected_shift' => 15,
    ],

    'selfie' => [
        'disk' => 'local',
        'prefix' => 'attendance/selfies',
        'retention_hours' => 720,
        'retention_chunk_size' => 200,
        'preview_ttl_seconds' => 5 * 60,
        'cleanup_lock_seconds' => 6 * 60 * 60,
        'max_size_bytes' => 1536 * 1024,
        'min_width' => 240,
        'min_height' => 240,
        'max_width' => 4096,
        'max_height' => 4096,
        'max_pixels' => 12_000_000,
        'output_max_dimension' => 1280,
        'jpeg_quality' => 82,
    ],
];
