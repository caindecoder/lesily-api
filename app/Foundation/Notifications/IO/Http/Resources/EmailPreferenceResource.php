<?php

namespace App\Foundation\Notifications\IO\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Foundation\Notifications\Entities\EmailPreference;

/**
 * @property-read EmailPreference $resource
 */
class EmailPreferenceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'notification_type' => $this->resource->notificationType->value,
            'email' => $this->resource->email,
            'locked' => $this->resource->notificationType->isCritical(),
        ];
    }
}
