<?php

namespace App\Foundation\Notifications\IO\Http\Resources;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;

/**
 * @mixin DatabaseNotification
 *
 * @property-read Carbon $created_at
 */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->getKey(),
            'notification_type' => $this->data['notification_type'],
            'company_id' => $this->getAttribute('company_id'),
            'company_name' => $this->data['company_name'],
            'details' => (object) $this->data['details'],
            'read_at' => $this->read_at?->toISOString(),
            'created_at' => $this->created_at->toISOString(),
        ];
    }
}
