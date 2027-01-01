<?php

namespace App\Companies\Memberships\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Get(
    path: EmergencyContactPaths::PATH,
    operationId: 'getEmergencyContact',
    security: [['sanctum' => []]],
    summary: 'Read the owner\'s emergency contact for the company.',
    tags: ['Memberships'],
    parameters: [new OA\PathParameter(name: EmergencyContactPaths::COMPANY_ID, description: EmergencyContactPaths::COMPANY_ID_TEXT, schema: new OA\Schema(type: 'string'))],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The emergency contact.', content: new OA\JsonContent(ref: EmergencyContactPaths::EMERGENCY_CONTACT)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company named is unknown, or no emergency contact is recorded.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Put(
    path: EmergencyContactPaths::PATH,
    operationId: 'updateEmergencyContact',
    security: [['sanctum' => []]],
    summary: 'Record or replace the owner\'s emergency contact for the company.',
    tags: ['Memberships'],
    parameters: [new OA\PathParameter(name: EmergencyContactPaths::COMPANY_ID, description: EmergencyContactPaths::COMPANY_ID_TEXT, schema: new OA\Schema(type: 'string'))],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The emergency contact as recorded.', content: new OA\JsonContent(ref: EmergencyContactPaths::EMERGENCY_CONTACT)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: ErrorResponses::VALIDATION_FAILED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'EmergencyContact',
    description: 'The person to reach about the owner in an emergency.',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['name', 'email', 'phone', 'relationship'],
            properties: [
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'email', type: ['string', 'null']),
                new OA\Property(property: 'phone', description: 'In E.164 form.', type: ['string', 'null']),
                new OA\Property(property: 'relationship', type: ['string', 'null'], enum: ['spouse', 'parent', 'sibling', 'business_partner', 'lawyer', 'other', null]),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
class EmergencyContactPaths
{
    protected const string EMERGENCY_CONTACT = '#/components/schemas/EmergencyContact';

    protected const string PATH = '/api/v1/companies/{companyId}/emergency-contact';

    protected const string COMPANY_ID = 'companyId';

    protected const string COMPANY_ID_TEXT = 'The company\'s id.';
}
