<?php

namespace App\Billing\Invoices\IO\Database\Repositories;

use Carbon\CarbonPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use App\Billing\Invoices\Entities\Invoice;
use App\Billing\Invoices\Enums\InvoiceStatus;
use App\Billing\Invoices\Enums\InvoiceStatusFilter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Billing\Invoices\UseCases\Commands\ListInvoicesCommand;
use App\Billing\Invoices\UseCases\Repositories\InvoiceRepositoryInterface;

/**
 * The invoice-list reader (UC-1-120) over the InvoiceProjector-maintained
 * `invoices` read model. SQL stays below this boundary (E11).
 */
class EloquentInvoiceRepository implements InvoiceRepositoryInterface
{
    /**
     * @return LengthAwarePaginator<int, Invoice>
     */
    public function listForCompany(string $companyId, ListInvoicesCommand $listInvoicesCommand): LengthAwarePaginator
    {
        $invoices = Invoice::query()->where('company_id', $companyId);

        if ($listInvoicesCommand->status !== null) {
            $this->applyStatusToken($invoices, $listInvoicesCommand->status);
        }

        if ($listInvoicesCommand->within !== null) {
            $this->applyIssuedWithin($invoices, $listInvoicesCommand->within);
        }

        return $invoices
            ->when($listInvoicesCommand->minAmount !== null, fn (Builder $builder) => $builder->where('amount_cents', '>=', $listInvoicesCommand->minAmount))
            ->when($listInvoicesCommand->maxAmount !== null, fn (Builder $builder) => $builder->where('amount_cents', '<=', $listInvoicesCommand->maxAmount))
            ->tap(fn (Builder $builder) => $this->applySort($builder, $listInvoicesCommand->sort))
            // page defaults HERE, never by falling through to Laravel's resolver:
            // that reads $request->input('page'), which would honour a body-supplied
            // page and bypass the whitelisted, validated query DTO (api-conventions §10.1).
            ->paginate(perPage: $listInvoicesCommand->perPage ?? 15, page: $listInvoicesCommand->page ?? 1);
    }

    public function findForCompany(string $companyId, string $invoiceId): ?Invoice
    {
        return Invoice::query()
            ->where('company_id', $companyId)
            ->whereKey($invoiceId)
            ->first();
    }

    public function findById(string $invoiceId): ?Invoice
    {
        return Invoice::query()
            ->whereKey($invoiceId)
            ->first();
    }

    /**
     * `within=from,to` filters on the issue date, both edges inclusive
     * (api-conventions §10.1 date-range convention; validated upstream by
     * ListInvoicesCommand and cast to a period, so both edges are dates here).
     *
     * @param  Builder<Invoice>  $invoices
     * @return Builder<Invoice>
     */
    protected function applyIssuedWithin(Builder $invoices, CarbonPeriod $carbonPeriod): Builder
    {
        return $invoices
            ->whereDate('issued_at', '>=', $carbonPeriod->getStartDate()->toDateString())
            ->whereDate('issued_at', '<=', $carbonPeriod->getIncludedEndDate()->toDateString());
    }

    /**
     * One whitelisted sort token → its ORDER BY (api-1-invoices §2 — `amount`
     * maps to the amount_cents column).
     *
     * @param  Builder<Invoice>  $invoices
     * @return Builder<Invoice>
     */
    protected function applySort(Builder $invoices, ?string $sort): Builder
    {
        $orderedInvoices = match ($sort) {
            'issued_at' => $invoices->orderBy('issued_at'),
            'amount' => $invoices->orderBy('amount_cents'),
            '-amount' => $invoices->orderByDesc('amount_cents'),
            // `-issued_at` explicit, and the documented default when absent.
            default => $invoices->orderByDesc('issued_at'),
        };

        // Stable tie-breaker: equal sort keys must not shuffle rows between
        // page requests of a paginated list (memberships precedent).
        return $orderedInvoices->orderBy('id');
    }

    /**
     * One whitelisted status token → its query arm. The stored SM-1-04 states
     * match the status column; `overdue` is the DERIVED view — pending past its
     * due date — never a stored value (s129 R4).
     *
     * @param  Builder<Invoice>  $invoices
     * @return Builder<Invoice>
     */
    protected function applyStatusToken(Builder $invoices, InvoiceStatusFilter $invoiceStatusFilter): Builder
    {
        return match ($invoiceStatusFilter) {
            InvoiceStatusFilter::Overdue => $invoices
                ->where('status', InvoiceStatus::Pending)
                ->whereDate('due_date', '<', CarbonImmutable::today()),
            InvoiceStatusFilter::Disputed => $invoices->where('has_dispute', true),
            default => $invoices->where('status', $invoiceStatusFilter->value),
        };
    }
}
