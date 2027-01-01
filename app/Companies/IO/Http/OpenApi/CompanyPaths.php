<?php

namespace App\Companies\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Post(
    path: '/api/v1/companies',
    operationId: 'addCompany',
    security: [['sanctum' => []]],
    summary: 'Add another company, with the signed-in member as its owner.',
    tags: ['Companies'],
    responses: [
        new OA\Response(response: Response::HTTP_CREATED, description: 'The company is added, on its trial.', content: new OA\JsonContent(ref: CompanyPaths::COMPANY)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_CONFLICT, description: 'The BR or EPF number is already registered, or the idempotency key is in use or was used for another request.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, the country is not supported, or no idempotency key was sent.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
        new OA\Response(response: Response::HTTP_SERVICE_UNAVAILABLE, description: 'The idempotency store could not be reached; try again.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
    ],
)]
#[OA\Get(
    path: '/api/v1/companies/{companyId}',
    operationId: 'getCompany',
    security: [['sanctum' => []]],
    summary: 'Read a company\'s details and the settings that apply to it.',
    tags: ['Companies'],
    parameters: [new OA\PathParameter(name: 'companyId', description: 'The company\'s id.', schema: new OA\Schema(type: 'string'))],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The company.', content: new OA\JsonContent(ref: CompanyPaths::COMPANY)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Put(
    path: '/api/v1/companies/{companyId}',
    operationId: 'updateCompany',
    security: [['sanctum' => []]],
    summary: 'Change a company\'s name or its own settings.',
    tags: ['Companies'],
    parameters: [new OA\PathParameter(name: 'companyId', description: 'The company\'s id.', schema: new OA\Schema(type: 'string'))],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The company as it now stands.', content: new OA\JsonContent(ref: CompanyPaths::COMPANY)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: ErrorResponses::VALIDATION_FAILED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'Company',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['id', 'name', 'br_number', 'epf_number', 'country', 'plan', 'status', 'trial_ends_at', 'settings'],
            properties: [
                new OA\Property(property: 'id', type: 'string'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'br_number', type: 'string'),
                new OA\Property(property: 'epf_number', type: 'string'),
                new OA\Property(property: 'country', type: 'string'),
                new OA\Property(property: 'plan', type: 'string', enum: ['free', 'starter', 'pro', 'enterprise', null], nullable: true),
                new OA\Property(property: 'status', type: 'string', enum: ['trial', 'trial_expired']),
                new OA\Property(property: 'trial_ends_at', type: 'string', format: 'date-time', nullable: true),
                new OA\Property(
                    property: 'settings',
                    required: ['timezone', 'currency', 'locale_default', 'fiscal_year_start_month', 'working_days_per_week', 'default_work_hours_per_day'],
                    properties: [
                        new OA\Property(property: 'timezone', type: 'string', nullable: true),
                        new OA\Property(property: 'currency', type: 'string', nullable: true),
                        new OA\Property(property: 'locale_default', type: 'string', nullable: true),
                        new OA\Property(property: 'fiscal_year_start_month', type: 'integer', nullable: true),
                        new OA\Property(property: 'working_days_per_week', type: 'integer', nullable: true),
                        new OA\Property(property: 'default_work_hours_per_day', type: 'number', nullable: true),
                    ],
                    type: 'object',
                ),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
class CompanyPaths
{
    public const string COMPANY = '#/components/schemas/Company';
}
