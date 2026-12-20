<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

class OwnSaveMethod
{
    public function run(): void
    {
        $this->save();
    }

    public function save(): void {}
}
