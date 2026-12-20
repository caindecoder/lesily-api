<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use App\Models\User;
use App\Companies\Entities\Company;

class ModelReads
{
    public function run(Company $company): void
    {
        User::query()->whereKey(1)->first();
        User::query()->get();
        User::query()->findOrFail(1);
        $company->users()->count();
    }
}
