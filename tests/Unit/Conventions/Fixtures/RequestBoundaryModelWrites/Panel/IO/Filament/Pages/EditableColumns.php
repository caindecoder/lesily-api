<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\TextInputColumn;

class EditableColumns
{
    public function run(): void
    {
        ToggleColumn::make('x');
        TextInputColumn::make('x');
        CheckboxColumn::make('x');
        SelectColumn::make('x');
    }
}
