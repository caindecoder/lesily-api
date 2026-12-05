<?php

namespace App\Foundation\Notifications\UseCases\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use App\Foundation\Notifications\Enums\NotificationType;

class SwitchableEmail implements ValidationRule
{
    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        /** @var array<string, mixed> $value */
        $notificationType = $value['notificationType'] ?? null;

        if (is_string($notificationType)
            && NotificationType::tryFrom($notificationType)?->isCritical() === true
            && filter_var($value['email'] ?? null, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === false) {
            $fail('Critical notifications cannot be disabled.');
        }
    }
}
