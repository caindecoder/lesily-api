<?php

namespace App\Billing\Subscriptions\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\CompanyContext;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Get(
    path: '/api/v1/plans',
    operationId: 'listPlans',
    security: [['sanctum' => []]],
    summary: 'List the plans a company can be on, with their features and prices.',
    tags: ['Billing'],
    parameters: [new OA\Parameter(ref: CompanyContext::REF)],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The plans, from Free to Enterprise.', content: new OA\JsonContent(ref: PlanPaths::PLANS)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'Plans',
    description: 'The plans a company can be on.',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            type: 'array',
            items: new OA\Items(
                required: ['code', 'label', 'features', 'monthly_price_cents', 'annual_price_cents', 'currency'],
                properties: [
                    new OA\Property(property: 'code', type: 'string', enum: ['free', 'starter', 'pro', 'enterprise']),
                    new OA\Property(property: 'label', type: 'string'),
                    new OA\Property(property: 'features', description: 'The features the plan includes.', type: 'array', items: new OA\Items(type: 'string')),
                    new OA\Property(property: 'monthly_price_cents', description: 'The price per user per month, in cents.', type: 'integer'),
                    new OA\Property(property: 'annual_price_cents', description: 'The price per user per month when paid yearly, in cents; null when the plan has no yearly price.', type: ['integer', 'null']),
                    new OA\Property(property: 'currency', type: 'string'),
                ],
                type: 'object',
            ),
        ),
    ],
    type: 'object',
)]
class PlanPaths
{
    protected const string PLANS = '#/components/schemas/Plans';
}
