<?php

namespace App\Foundation\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Parameter(
    parameter: 'CompanyContext',
    name: 'X-Company-Context',
    description: 'The id of the company the request acts in.',
    in: 'header',
    required: true,
    schema: new OA\Schema(type: 'string'),
)]
class CompanyContext
{
    public const string REF = '#/components/parameters/CompanyContext';
}
