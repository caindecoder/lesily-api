<?php

namespace App\Foundation\AuditTrail\IO\Filament\Pages;

use App\Models\User;
use Filament\Pages\Page;
use Filament\Tables\Table;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Livewire\Attributes\Url;
use App\Companies\Entities\Company;
use Filament\Tables\Filters\Filter;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\SelectFilter;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use Filament\Tables\Concerns\InteractsWithTable;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\IO\Filament\Components\CompanyPicker;
use App\Foundation\RolesPermissions\Services\PlatformAdminAllowlist;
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

    /**
     * @var array<string, mixed> | null
     */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function table(Table $table): Table
    {
        return $table
            ->records(fn (array $filters, int $page): LengthAwarePaginator => $this->auditEntries([
                'company' => $filters['who']['company'] ?? null,
                'actor' => $filters['who']['actor'] ?? null,
                'platformOnly' => ($filters['platformOnly']['isActive'] ?? false) ? 'true' : null,
                'within' => $this->withinOf($filters['within'] ?? []),
                'action' => $filters['action']['value'] ?? null,
                'subject_type' => $filters['subjectType']['value'] ?? null,
                'subjectId' => $filters['subjectId']['subjectId'] ?? null,
                'page' => $page,
            ]))
            ->paginated([self::PAGE_SIZE])
            ->columns([
                TextColumn::make('recorded_at')->label('When')->dateTime('Y-m-d H:i'),
                TextColumn::make('company')
                    ->state(fn (AuditEntry $auditEntry): string => $auditEntry->getAttribute('company_name') ?? 'Platform'),
                TextColumn::make('who')->label('Who acted')
                    ->state(fn (AuditEntry $auditEntry): string => $auditEntry->actor_label ?? __('dsar.codes.actor.system')),
                TextColumn::make('actor_role_name')->label('Role'),
                TextColumn::make('action')
                    ->state(fn (AuditEntry $auditEntry): string => __("dsar.codes.action.{$auditEntry->action->value}")),
                TextColumn::make('subject_type')->label('Subject')
                    ->state(fn (AuditEntry $auditEntry): string => __("dsar.codes.subject_type.{$auditEntry->subject_type->value}")),
                TextColumn::make('description'),
                TextColumn::make('severity'),
                TextColumn::make('changes')->state(fn (AuditEntry $auditEntry): string => $this->changesOf($auditEntry)),
            ])
            ->recordActions([
                Action::make('details')->label('Details')->modalHeading('Where the action came from')->modalSubmitAction(false)
                    ->schema([
                        TextEntry::make('ip_address')->label('Address')->placeholder('—'),
                        TextEntry::make('user_agent')->label('Device')->placeholder('—'),
                        TextEntry::make('request_id')->label('Request id')->placeholder('—'),
                    ]),
            ])
            ->filters([
                Filter::make('who')->label('Company and person')->schema([
                    CompanyPicker::make('company')->live()->afterStateUpdated(fn (Set $set) => $set('actor', null)),
                    Select::make('actor')->label('Who acted')->options(fn (Get $get): array => $this->whoActedChoices($get('company'))),
                ]),
                Filter::make('platformOnly')->label('Platform only')->toggle(),
                Filter::make('within')->label('Recorded')->schema([
                    DatePicker::make('from')->label('From'),
                    DatePicker::make('until')->label('Until'),
                ]),
                SelectFilter::make('action')->options($this->wordsOf(AuditAction::cases(), 'action')),
                SelectFilter::make('subjectType')->label('Subject')->options($this->wordsOf(AuditSubjectType::cases(), 'subject_type')),
                Filter::make('subjectId')->label('Subject id')->schema([TextInput::make('subjectId')->label('Subject id')]),
            ]);
    }

    /**
     * Each changed field: old → new, or "hidden" for a field stored encrypted — nothing is decrypted.
     */
    protected function changesOf(AuditEntry $auditEntry): string
    {
        /** @var array<string, array{from: bool|int|string|null, to: bool|int|string|null, encrypted?: bool}> $fieldChanges */
        $fieldChanges = $auditEntry->metadata['changes'] ?? [];

        return collect($fieldChanges)
            ->map(fn (array $fieldChange, string $field): string => ($fieldChange['encrypted'] ?? false) === true
                ? "{$field}: hidden"
                : "{$field}: {$this->wordFor($fieldChange['from'])} → {$this->wordFor($fieldChange['to'])}")
            ->implode('; ');
    }

    protected function wordFor(bool|int|string|null $value): string
    {
        return match ($value) {
            true => 'on',
            false => 'off',
            null => '—',
            default => "{$value}",
        };
    }

    /**
     * All Lesily staff, each staff member, then the picked company's members — each by name.
     *
     * @return array<string, string>
     */
    protected function whoActedChoices(?string $companyId): array
    {
        $whoActedChoices = ['lesily_support' => 'All Lesily staff'] + User::namesOf(app(PlatformAdminAllowlist::class)->userIds());

        return $companyId === null ? $whoActedChoices : $whoActedChoices + Company::memberNamesOf($companyId);
    }

    /**
     * A "from,until" range for the command — one side left empty is the command's to refuse.
     *
     * @param  array<string, mixed>  $within
     */
    protected function withinOf(array $within): ?string
    {
        $from = $within['from'] ?? null;
        $until = $within['until'] ?? null;

        if ($from === null && $until === null) {
            return null;
        }

        return "{$from},{$until}";
    }

    /**
     * @param  list<AuditAction>|list<AuditSubjectType>  $codes
     * @return array<string, string>
     */
    protected function wordsOf(array $codes, string $family): array
    {
        return collect($codes)
            ->mapWithKeys(fn (AuditAction|AuditSubjectType $code): array => [$code->value => __("dsar.codes.{$family}.{$code->value}")])
            ->all();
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
