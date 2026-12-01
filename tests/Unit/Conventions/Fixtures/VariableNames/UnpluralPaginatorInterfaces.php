<?php

namespace Tests\Unit\Conventions\Fixtures\VariableNames;

use App\Billing\Invoices\Entities\Invoice;
use Illuminate\Contracts\Pagination\Paginator;
use App\Compliance\Dsar\Entities\DsarRequestRecord;
use Illuminate\Contracts\Pagination\CursorPaginator;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class UnpluralPaginatorInterfaces
{
    /**
     * @param  LengthAwarePaginator<int, DsarRequestRecord>  $page
     * @param  Paginator<int, Invoice>  $simple
     * @param  CursorPaginator<int, BreachIncidentRecord>  $cursor
     */
    public function scan(
        LengthAwarePaginator $page,
        Paginator $simple,
        CursorPaginator $cursor,
        LengthAwarePaginator $rows,
    ): void {
        //
    }
}
