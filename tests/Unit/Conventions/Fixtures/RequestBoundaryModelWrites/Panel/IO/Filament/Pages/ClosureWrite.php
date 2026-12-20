<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Filament\Actions\Action;
use App\Companies\Entities\Company;

class ClosureWrite
{
    public function run(): void
    {
        Action::make('rename')->action(fn (Company $company) => $company->update([]));
    }
}
