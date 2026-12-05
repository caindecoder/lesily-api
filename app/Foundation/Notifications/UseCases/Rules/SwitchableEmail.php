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
        if (NotificationType::tryFrom($value['notificationType'] ?? '')?->isCritical() === true) {
            $fail('Critical notifications cannot be disabled.');
        }
    }
}
