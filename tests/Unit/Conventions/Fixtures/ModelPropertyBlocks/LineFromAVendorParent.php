<?php

namespace Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks;

use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;

/**
 * @property int<0, max> $id
 * @property ?string $aggregate_uuid
 * @property int<0, max>|null $aggregate_version
 * @property int<0, max> $event_version
 * @property string $event_class
 * @property array<string, mixed> $event_properties
 * @property string $created_at
 * @property ?string $company_id
 */
class LineFromAVendorParent extends EloquentStoredEvent {}
