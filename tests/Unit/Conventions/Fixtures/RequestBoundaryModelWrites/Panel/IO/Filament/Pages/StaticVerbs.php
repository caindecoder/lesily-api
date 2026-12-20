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
        User::forceDestroy();
        User::truncate();
        User::insertUsing();
        User::insertOrIgnoreUsing();
        User::insertOrIgnoreReturning();
        User::createOrFirst();
        User::incrementOrCreate();
        User::updateFrom();
        User::restoreOrCreate();
        User::createOrRestore();
        User::incrementEach();
        User::decrementEach();
        User::increment();
        User::decrement();
        User::fillAndInsert();
        User::fillAndInsertOrIgnore();
        User::fillAndInsertGetId();
    }
}
