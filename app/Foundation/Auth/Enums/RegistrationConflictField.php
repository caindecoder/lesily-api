<?php

namespace App\Foundation\Auth\Enums;

enum RegistrationConflictField
{
    case Email;
    case BrNumber;
    case EpfNumber;
}
