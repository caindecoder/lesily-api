<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use App\Models\User;

class InstanceVerbs
{
    public function run(User $user): void
    {
        $user->save();
        $user->update();
        $user->delete();
        $user->forceDelete();
        $user->restore();
        $user->insert();
        $user->insertGetId();
        $user->insertOrIgnore();
        $user->updateOrInsert();
        $user->upsert();
        $user->create();
        $user->forceCreate();
        $user->createMany();
        $user->saveMany();
        $user->push();
        $user->forceFill();
        $user->increment();
        $user->decrement();
        $user->touch();
        $user->updateOrCreate();
        $user->firstOrCreate();
        $user->attach();
        $user->detach();
        $user->sync();
        $user->syncWithoutDetaching();
        $user->toggle();
        $user->associate();
        $user->dissociate();
        $user->saveQuietly();
        $user->deleteOrFail();
        $user->SAVE();
        $user->truncate();
        $user->incrementEach();
        $user->decrementEach();
        $user->insertUsing();
        $user->createOrFirst();
        $user->incrementOrCreate();
        $user->saveOrIgnore();
        $user->updateExistingPivot();
        $user->syncWithPivotValues();
        $user->updateFrom();
        $user->insertOrIgnoreReturning();
        $user->insertOrIgnoreUsing();
        $user->restoreOrCreate();
        $user->createOrRestore();
        $user->touchOwners();
        $user->touchIfTouching();
        $user->forceCreateMany();
        $user->disassociate();
        $user->fillAndInsert();
        $user->fillAndInsertOrIgnore();
        $user->fillAndInsertGetId();
    }
}
