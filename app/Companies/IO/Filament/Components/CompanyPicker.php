<?php

namespace App\Companies\IO\Filament\Components;

use App\Companies\Entities\Company;
use Filament\Forms\Components\Select;

class CompanyPicker
{
    public static function make(string $name): Select
    {
        return Select::make($name)->label('Company')->searchable()
            ->getSearchResultsUsing(fn (string $search): array => Company::namesMatching($search))
            ->getOptionLabelUsing(fn (string $value): ?string => Company::namesOf([$value])[$value] ?? null);
    }
}
