<?php

namespace App\Compliance\Breach\IO\Filament\Components;

use Filament\Forms\Components\Select;
use App\Compliance\Breach\Enums\BreachDataType;

class BreachDataTypePicker
{
    public static function make(): Select
    {
        return Select::make('dataTypes')->label('Data types')->multiple()
            ->options(array_column(BreachDataType::cases(), 'value', 'value'));
    }
}
