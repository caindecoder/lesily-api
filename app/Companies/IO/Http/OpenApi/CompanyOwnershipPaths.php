<?php

namespace App\Companies\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Patch(
    path: '/api/v1/companies/{companyId}/owner',
    operationId: 'transferCompanyOwnership',
    security: [['sanctum' => []]],
    summary: 'Hand the company\'s owner seat to another member.',
    tags: ['Companies'],
    parameters: [new OA\PathParameter(name: 'companyId', description: 'The company\'s id.', schema: new OA\Schema(type: 'string'))],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The company\'s new owner.', content: new OA\JsonContent(ref: '#/components/schemas/CompanyOwner')),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_CONFLICT, description: 'Another change to the owner is in progress, or the owner changed since it was read; try again.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, or the member named is the current owner or not a member of the company.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'CompanyOwner',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['company_id', 'owner'],
            properties: [
                new OA\Property(property: 'company_id', type: 'string'),
                new OA\Property(
                    property: 'owner',
                    required: ['id', 'name', 'email'],
                    properties: [
                        new OA\Property(property: 'id', type: 'string'),
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'email', type: 'string'),
                    ],
                    type: 'object',
                ),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
class CompanyOwnershipPaths {}
