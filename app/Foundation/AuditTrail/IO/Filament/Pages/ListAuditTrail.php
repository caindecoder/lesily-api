<?php

namespace App\Foundation\AuditTrail\IO\Filament\Pages;

use Filament\Pages\Page;
use Filament\Tables\Table;
use Filament\Schemas\Schema;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Schemas\Components\EmbeddedTable;
use Illuminate\Pagination\LengthAwarePaginator;
use Filament\Tables\Concerns\InteractsWithTable;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\IO\Filament\Components\CompanyPicker;
use App\Foundation\Auth\IO\Filament\Concerns\ListsRecordsThroughAUseCase;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Foundation\AuditTrail\UseCases\Commands\ListAuditTrailAsAdminCommand;
use App\Foundation\AuditTrail\UseCases\Interactors\ListAuditTrailAsAdminInteractor;

class ListAuditTrail extends Page implements HasTable
{
    use ActsAsTheSignedInStaffMember;
    use InteractsWithTable;
    use ListsRecordsThroughAUseCase;

    protected const int PAGE_SIZE = 15;

    protected static ?string $slug = 'audit-trail';

    protected static ?string $title = 'Audit trail';

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function table(Table $table): Table
    {
        return $table
            ->records(fn (array $filters, int $page): LengthAwarePaginator => $this->auditEntries([
                'company' => $filters['who']['company'] ?? null,
                'platformOnly' => ($filters['platformOnly']['isActive'] ?? false) ? 'true' : null,
                'page' => $page,
            ]))
            ->paginated([self::PAGE_SIZE])
            ->columns([
                TextColumn::make('recorded_at')->label('When')->dateTime('Y-m-d H:i'),
            ])
            ->filters([
                Filter::make('who')->label('Company and person')->schema([CompanyPicker::make('company')]),
                Filter::make('platformOnly')->label('Platform only')->toggle(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return LengthAwarePaginator<int, AuditEntry>
     */
    protected function auditEntries(array $input): LengthAwarePaginator
    {
        $listAuditTrailAsAdminCommand = $this->listCommandOrRefusal(ListAuditTrailAsAdminCommand::class, $input);

        if ($listAuditTrailAsAdminCommand === null) {
            return new LengthAwarePaginator([], 0, self::PAGE_SIZE);
        }

        return app(ListAuditTrailAsAdminInteractor::class)->execute($listAuditTrailAsAdminCommand, $this->platformAdmin(), $this->requestOrigin());
    }
}
