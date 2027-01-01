<?php

namespace App\Foundation\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ErrorEnvelope',
    description: 'The body of every refusal and failure the API answers.',
    required: ['status', 'message', 'error_code', 'errors', 'correlation_id'],
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['error']),
        new OA\Property(property: 'message', type: 'string'),
        new OA\Property(property: 'error_code', type: 'string', description: 'The refusal\'s code, one of the API\'s error codes.'),
        new OA\Property(
            property: 'errors',
            description: 'Each field the request got wrong, with its messages; empty when the refusal is not about a field.',
            type: 'object',
            additionalProperties: new OA\AdditionalProperties(type: 'array', items: new OA\Items(type: 'string')),
        ),
        new OA\Property(property: 'correlation_id', type: 'string', nullable: true),
        new OA\Property(property: 'retry_after', type: 'integer', description: 'Seconds to wait before asking again.'),
        new OA\Property(property: 'upgrade_url', type: 'string'),
        new OA\Property(property: 'upgrade_to', type: 'string'),
        new OA\Property(property: 'google_email', type: 'string'),
        new OA\Property(property: 'google_name', type: 'string'),
        new OA\Property(property: 'required_permission', type: 'string'),
        new OA\Property(property: 'current_status', type: 'string'),
    ],
    type: 'object',
)]
class ErrorEnvelope
{
    public const string REF = '#/components/schemas/ErrorEnvelope';
}
