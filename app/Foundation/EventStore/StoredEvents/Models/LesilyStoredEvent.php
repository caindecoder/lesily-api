<?php

namespace App\Foundation\EventStore\StoredEvents\Models;

use Illuminate\Database\Eloquent\Builder;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent as BaseEloquentStoredEvent;

/**
 * @property string $event_class
 * @property string|null $company_id
 * @property int<0, max> $id
 * @property ?string $aggregate_uuid
 * @property int<0, max>|null $aggregate_version
 * @property int<0, max> $event_version
 * @property array<string, mixed> $event_properties
 * @property string $created_at
 */
class LesilyStoredEvent extends BaseEloquentStoredEvent
{
    protected static function booted(): void
    {
        static::saving(function (LesilyStoredEvent $lesilyStoredEvent): void {
            $lesilyStoredEvent->company_id = data_get($lesilyStoredEvent->meta_data, 'company_id');
        });
    }

    /**
     * @param  Builder<LesilyStoredEvent>  $lesilyStoredEvents
     */
    public function scopeWhereForCompany(Builder $lesilyStoredEvents, string $companyId): void
    {
        $lesilyStoredEvents->where('company_id', $companyId);
    }
}
