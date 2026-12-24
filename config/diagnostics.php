<?php

return [
    'heartbeat_path' => storage_path('app/cron-heartbeat.json'),
    'heartbeat_max_age_minutes' => 30,
    'storage_file_warning_threshold' => 20000,
    'exposure_timeout_seconds' => 3,
    'simulate_proc_open' => null,
];
