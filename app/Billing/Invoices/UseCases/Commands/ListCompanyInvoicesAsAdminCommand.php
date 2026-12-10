<?php

namespace App\Billing\Invoices\UseCases\Commands;

use App\Companies\Entities\Company;
use Spatie\LaravelData\Attributes\WithCast;
use App\Foundation\UseCases\Casts\ModelCast;

class ListCompanyInvoicesAsAdminCommand extends ListInvoicesCommand
{
    #[WithCast(ModelCast::class, Company::class)]
    public Company $company;
}
