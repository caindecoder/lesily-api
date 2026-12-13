<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;
use App\Companies\Entities\Company;

final class QueryAndRelationCreates
{
    public function build(Company $company): void
    {
        User::query()->create(['name' => 'Kamala Fernando']);
        $company->addons()->create(['addon' => 'template_engine']);
    }
}
