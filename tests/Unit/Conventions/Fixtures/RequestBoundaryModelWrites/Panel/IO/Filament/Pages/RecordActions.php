<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Filament\Actions\EditAction;
use Filament\Actions\AttachAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DetachAction;
use Filament\Actions\ImportAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\AssociateAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Actions\ForceDeleteBulkAction;

class RecordActions
{
    public function run(): void
    {
        CreateAction::make('x');
        EditAction::make('x');
        DeleteAction::make('x');
        DeleteBulkAction::make('x');
        ForceDeleteAction::make('x');
        ForceDeleteBulkAction::make('x');
        RestoreAction::make('x');
        RestoreBulkAction::make('x');
        ReplicateAction::make('x');
        AttachAction::make('x');
        DetachAction::make('x');
        DetachBulkAction::make('x');
        AssociateAction::make('x');
        DissociateAction::make('x');
        DissociateBulkAction::make('x');
        ImportAction::make('x');
    }
}
