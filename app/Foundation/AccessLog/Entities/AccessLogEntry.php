<?php

namespace App\Foundation\AccessLog\Entities;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Database\Factories\AccessLogEntryFactory;
use App\Foundation\AccessLog\Enums\AccessEvent;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use App\Foundation\AccessLog\Enums\AccessEventReason;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * One access_log row: an access outcome, never a data change. Rows are written
 * once; only a folded refusal's occurrences and last_seen_at may move.
 *
 * @property string $id
 * @property ?string $company_id
 * @property ?string $user_id
 * @property AccessEvent $event
 * @property ?AccessEventReason $reason
 * @property string $http_method
 * @property string $route
 * @property int<0, max> $status
 * @property ?string $error_code
 * @property ?string $ip_address
 * @property ?string $user_agent
 * @property ?string $request_id
 * @property int<0, max> $occurrences
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 */
class AccessLogEntry extends Model
{
    /** @use HasFactory<AccessLogEntryFactory> */
    use HasFactory;

    use HasUuids;

    public $timestamps = false;

    /** Eloquent would guess access_log_entries; the designed name is singular. */
    protected $table = 'access_log';

    protected $fillable = [
        'company_id',
        'user_id',
        'event',
        'reason',
        'http_method',
        'route',
        'status',
        'error_code',
        'ip_address',
        'user_agent',
        'request_id',
        'first_seen_at',
        'last_seen_at',
    ];

    protected $casts = [
        'event' => AccessEvent::class,
        'reason' => AccessEventReason::class,
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    protected static function newFactory(): AccessLogEntryFactory
    {
        return AccessLogEntryFactory::new();
    }
}
