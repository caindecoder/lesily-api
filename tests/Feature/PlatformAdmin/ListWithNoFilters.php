<?php

namespace Tests\Feature\PlatformAdmin;

use Filament\Pages\Page;
use Filament\Tables\Table;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Schemas\Components\EmbeddedTable;
use Illuminate\Pagination\LengthAwarePaginator;
use Filament\Tables\Concerns\InteractsWithTable;
use App\Foundation\Auth\IO\Filament\Concerns\ListsRecordsThroughAUseCase;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;

class ListWithNoFilters extends Page implements HasTable
{
    use ActsAsTheSignedInStaffMember;
    use InteractsWithTable;
    use ListsRecordsThroughAUseCase;

    protected const int PAGE_SIZE = 15;

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function table(Table $table): Table
    {
        return $table
            ->records(fn (): LengthAwarePaginator => new LengthAwarePaginator(['contoso' => ['name' => 'Contoso']], 1, self::PAGE_SIZE))
            ->paginated([self::PAGE_SIZE])
            ->columns([TextColumn::make('name')]);
    }
}
