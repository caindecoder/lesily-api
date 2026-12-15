<?php

namespace App\Compliance\Breach\Enums;

enum BreachStage: string
{
    case Recorded = 'recorded';
    case CompaniesNotified = 'companies_notified';
    case Resolved = 'resolved';
    case FalseAlarm = 'false_alarm';

    public function label(): string
    {
        return match ($this) {
            self::Recorded => 'Recorded',
            self::CompaniesNotified => 'Companies notified',
            self::Resolved => 'Resolved',
            self::FalseAlarm => 'False alarm',
        };
    }
}
