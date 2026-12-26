<?php

namespace App\Models\Concerns;

use App\Support\DashboardCache;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Eloquent\Model;

trait HasDocumentLifecycle
{
    protected static function bootHasDocumentLifecycle(): void
    {
        static::saving(function (Model $model): void {
            $date = $model->getAttribute('date');

            if ($date !== null && ! $model->isDirty('doc_year') && ($model->getAttribute('doc_year') === null || ($model->isDirty('date') && $model->getOriginal('number') === null))) {
                $model->setAttribute('doc_year', (int) Carbon::parse($date)->format('Y'));
            }
        });

        static::saved(fn () => DashboardCache::forget());
        static::deleted(fn () => DashboardCache::forget());

        static::deleting(function (Model $model): void {
            if ($model->getAttribute('status') !== 'draft') {
                throw new DomainException('Dokumen yang sudah terbit atau dibatalkan tidak dapat dihapus.');
            }
        });
    }
}
