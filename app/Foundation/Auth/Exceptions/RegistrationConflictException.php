<?php

namespace App\Foundation\Auth\Exceptions;

use RuntimeException;
use App\Foundation\Auth\Enums\RegistrationConflictField;

/**
 * A registration carried a globally-unique identifier that is already in use.
 * The carried field (email / BR / EPF) lets the render handler answer a
 * field-specific 409 (api-conventions §6: a duplicate is a well-formed value
 * conflicting with current state, not malformed input).
 */
class RegistrationConflictException extends RuntimeException
{
    private function __construct(public readonly RegistrationConflictField $registrationConflictField, string $message)
    {
        parent::__construct($message);
    }

    public static function forEmail(): self
    {
        return new self(RegistrationConflictField::Email, 'This email is already registered. Try logging in.');
    }

    public static function forBrNumber(): self
    {
        return new self(RegistrationConflictField::BrNumber, 'This BR number is already registered.');
    }

    public static function forEpfNumber(): self
    {
        return new self(RegistrationConflictField::EpfNumber, 'This EPF number is already registered.');
    }
}
