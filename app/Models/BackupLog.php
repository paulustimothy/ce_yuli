<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BackupLog extends Model
{
    public const STALE_MINUTES = 30;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'last_downloaded_at' => 'datetime',
        ];
    }

    public function isStaleRunning(): bool
    {
        return $this->status === 'running'
            && $this->started_at !== null
            && $this->started_at->lt(now()->subMinutes(self::STALE_MINUTES));
    }

    public function effectiveStatus(): string
    {
        return $this->isStaleRunning() ? 'failed' : $this->status;
    }
}
