<?php

namespace App\Compliance\Dsar\IO\Filament\Pages;

use Closure;
use Filament\Pages\Page;
use Illuminate\Support\Str;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Filament\Schemas\Components\Section;
use Filament\Infolists\Components\TextEntry;
use App\Compliance\Dsar\Entities\DsarRequestRecord;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use App\Compliance\Dsar\UseCases\Commands\ReviewDsarRequestAsAdminCommand;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Compliance\Dsar\UseCases\Interactors\ReviewDsarRequestAsAdminInteractor;

class ReviewDsarRequest extends Page
{
    use ActsAsTheSignedInStaffMember;

    protected static ?string $slug = 'dsar-requests/{dsarRequest}';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'DSAR request';

    #[Locked]
    public string $dsarRequestId;

    /** @var array<string, int|string|null> */
    #[Locked]
    public array $details;

    /** @var array{id: string, name: string} */
    #[Locked]
    public array $company;

    /** @var array<string, string|null> */
    #[Locked]
    public array $people;

    /** @var array<string, string|null> */
    #[Locked]
    public array $moments;

    public function mount(string $dsarRequest): void
    {
        $reviewDsarRequestAsAdminCommand = ReviewDsarRequestAsAdminCommand::validateAndCreate(['dsarRequest' => $dsarRequest]);
        $reviewedDsarRequest = app(ReviewDsarRequestAsAdminInteractor::class)
            ->execute($reviewDsarRequestAsAdminCommand, $this->platformAdmin(), $this->requestOrigin());

        $this->dsarRequestId = $reviewedDsarRequest->getKey();
        $this->details = [
            'id' => $reviewedDsarRequest->getKey(),
            'type' => Str::ucfirst($reviewedDsarRequest->request_type),
            'status' => $reviewedDsarRequest->status->label(),
            'deadline' => $reviewedDsarRequest->sla_deadline->format('Y-m-d'),
            'daysLeft' => $reviewedDsarRequest->daysRemaining(),
            'rejectionReason' => $reviewedDsarRequest->rejection_reason,
            'downloadOpen' => $reviewedDsarRequest->isDownloadWindowOpen() ? 'Yes' : 'No',
            'downloadExpires' => $reviewedDsarRequest->download_expires_at?->format('Y-m-d'),
        ];
        $this->company = ['id' => $reviewedDsarRequest->company->getKey(), 'name' => $reviewedDsarRequest->company->name];
        $this->people = ['subject' => $reviewedDsarRequest->subject->name, 'requestedBy' => $reviewedDsarRequest->requestedBy->name];
        $this->moments = $this->momentsOf($reviewedDsarRequest);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->sectionOf('Request', fn (): array => $this->details, ['id' => 'Request', 'type' => 'Type', 'status' => 'Status', 'deadline' => 'Deadline', 'daysLeft' => 'Days left', 'rejectionReason' => 'Reason it was rejected', 'downloadOpen' => 'Download open', 'downloadExpires' => 'Download expires']),
            Section::make('Company')->schema([
                TextEntry::make('companyName')->label('Name')->state($this->company['name'])
                    ->url(ViewCompanyDetail::getUrl(['company' => $this->company['id']])),
            ]),
            $this->sectionOf('People', fn (): array => $this->people, ['subject' => 'Data subject', 'requestedBy' => 'Requested by']),
            $this->sectionOf('Timeline', fn (): array => $this->moments, ['requested' => 'Requested', 'slaBreached' => 'SLA breached', 'fulfilled' => 'Fulfilled', 'rejected' => 'Rejected', 'withdrawn' => 'Withdrawn', 'downloadExpired' => 'Download expired']),
        ]);
    }

    /**
     * @return array<string, string|null>
     */
    protected function momentsOf(DsarRequestRecord $dsarRequest): array
    {
        return [
            'requested' => $dsarRequest->requested_at->format('Y-m-d'),
            'slaBreached' => $dsarRequest->sla_breached_at?->format('Y-m-d'),
            'fulfilled' => $dsarRequest->completed_at?->format('Y-m-d'),
            'rejected' => $dsarRequest->rejected_at?->format('Y-m-d'),
            'withdrawn' => $dsarRequest->cancelled_at?->format('Y-m-d'),
            'downloadExpired' => $dsarRequest->download_expired_at?->format('Y-m-d'),
        ];
    }

    /**
     * @param  Closure(): array<string, int|string|null>  $values
     * @param  array<string, string>  $labels
     */
    protected function sectionOf(string $heading, Closure $values, array $labels): Section
    {
        return Section::make($heading)
            ->schema(collect($labels)
                ->map(fn (string $label, string $key): TextEntry => TextEntry::make($key)->label($label)->state(fn (): int|string|null => $values()[$key])->placeholder('—'))
                ->values()
                ->all());
    }
}
