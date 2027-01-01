<?php

namespace App\Companies\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Get(
    path: DataProtectionOfficerPaths::PATH,
    operationId: 'getDataProtectionOfficer',
    security: [['sanctum' => []]],
    summary: 'Read the company\'s data protection officer.',
    tags: ['Companies'],
    parameters: [new OA\PathParameter(name: DataProtectionOfficerPaths::COMPANY_ID, description: DataProtectionOfficerPaths::COMPANY_ID_TEXT, schema: new OA\Schema(type: 'string'))],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The data protection officer.', content: new OA\JsonContent(ref: DataProtectionOfficerPaths::DATA_PROTECTION_OFFICER)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company named is unknown, or no data protection officer is recorded.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Put(
    path: DataProtectionOfficerPaths::PATH,
    operationId: 'setDataProtectionOfficer',
    security: [['sanctum' => []]],
    summary: 'Record or replace the company\'s data protection officer.',
    tags: ['Companies'],
    parameters: [new OA\PathParameter(name: DataProtectionOfficerPaths::COMPANY_ID, description: DataProtectionOfficerPaths::COMPANY_ID_TEXT, schema: new OA\Schema(type: 'string'))],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The data protection officer as recorded.', content: new OA\JsonContent(ref: DataProtectionOfficerPaths::DATA_PROTECTION_OFFICER)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: ErrorResponses::VALIDATION_FAILED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Delete(
    path: DataProtectionOfficerPaths::PATH,
    operationId: 'removeDataProtectionOfficer',
    security: [['sanctum' => []]],
    summary: 'Remove the company\'s data protection officer.',
    tags: ['Companies'],
    parameters: [new OA\PathParameter(name: DataProtectionOfficerPaths::COMPANY_ID, description: DataProtectionOfficerPaths::COMPANY_ID_TEXT, schema: new OA\Schema(type: 'string'))],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'No data protection officer is recorded now.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'DataProtectionOfficer',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['name', 'email', 'phone'],
            properties: [
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'email', type: 'string'),
                new OA\Property(property: 'phone', type: 'string', nullable: true),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
class DataProtectionOfficerPaths
{
    public const string DATA_PROTECTION_OFFICER = '#/components/schemas/DataProtectionOfficer';

    protected const string PATH = '/api/v1/companies/{companyId}/data-protection-officer';

    protected const string COMPANY_ID = 'companyId';

    protected const string COMPANY_ID_TEXT = 'The company\'s id.';
}
