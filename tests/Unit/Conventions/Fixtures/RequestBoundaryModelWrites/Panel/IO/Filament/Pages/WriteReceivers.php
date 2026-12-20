<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use App\Models\User;
use App\Companies\Entities\Company;

class WriteReceivers
{
    public function run(Company $company): void
    {
        User::query()->whereKey(1)->update([]);
        $company->users()->attach(1);
        User::query()->toBase()->insert([]);
    }
}
