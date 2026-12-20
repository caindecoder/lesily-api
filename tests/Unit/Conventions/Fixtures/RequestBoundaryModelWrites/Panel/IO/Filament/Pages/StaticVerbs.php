<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use App\Models\User;

class StaticVerbs
{
    public function run(): void
    {
        User::create();
        User::forceCreate();
        User::insert();
        User::insertGetId();
        User::insertOrIgnore();
        User::updateOrInsert();
        User::upsert();
        User::updateOrCreate();
        User::firstOrCreate();
        User::destroy();
        User::createQuietly();
    }
}
