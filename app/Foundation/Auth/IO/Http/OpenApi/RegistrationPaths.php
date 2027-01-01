<?php

namespace App\Foundation\Auth\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Post(
    path: '/api/v1/auth/register',
    operationId: 'registerOwner',
    summary: 'Sign up as the owner of a new company.',
    tags: ['Auth'],
    responses: [
        new OA\Response(
            response: Response::HTTP_CREATED,
            description: 'The owner and the company are created, and the owner is signed in.',
            content: new OA\JsonContent(ref: '#/components/schemas/Registered'),
        ),
        new OA\Response(
            response: Response::HTTP_CONFLICT,
            description: 'The email, BR number or EPF number is already registered.',
            content: new OA\JsonContent(ref: ErrorEnvelope::REF),
        ),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: ErrorResponses::VALIDATION_FAILED),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: ErrorResponses::RATE_LIMITED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'Registered',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['token', 'user', 'company'],
            properties: [
                new OA\Property(property: 'token', type: 'string'),
                new OA\Property(
                    property: 'user',
                    required: ['id', 'name', 'email'],
                    properties: [
                        new OA\Property(property: 'id', type: 'string'),
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'email', type: 'string'),
                    ],
                    type: 'object',
                ),
                new OA\Property(
                    property: 'company',
                    required: ['id'],
                    properties: [new OA\Property(property: 'id', type: 'string')],
                    type: 'object',
                ),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
class RegistrationPaths {}
