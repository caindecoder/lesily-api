<?php

namespace App\Foundation\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'Pagination',
    description: 'Which page of a list this is, and how the list is paged.',
    required: ['page', 'per_page', 'total', 'last_page'],
    properties: [
        new OA\Property(property: 'page', description: 'The page number, from 1.', type: 'integer'),
        new OA\Property(property: 'per_page', description: 'The most rows a page holds.', type: 'integer'),
        new OA\Property(property: 'total', description: 'The rows across every page.', type: 'integer'),
        new OA\Property(property: 'last_page', description: 'The number of the last page.', type: 'integer'),
    ],
    type: 'object',
)]
class Pagination
{
    public const string REF = '#/components/schemas/Pagination';
}
