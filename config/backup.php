<?php

return [
    'path' => env('BACKUP_PATH') ?: storage_path('app/backups'),
    'mysqldump_path' => env('BACKUP_MYSQLDUMP_PATH', 'mysqldump'),
    'mysql_path' => env('BACKUP_MYSQL_PATH', ''),
    'extra_path' => env('BACKUP_EXTRA_PATH', ''),
];
