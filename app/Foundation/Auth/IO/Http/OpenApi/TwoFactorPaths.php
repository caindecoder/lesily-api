<?php

namespace App\Foundation\Auth\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

#[OA\Post(
    path: '/api/v1/auth/2fa/enable',
    operationId: 'enableTwoFactor',
    security: [['sanctum' => []]],
    summary: 'Start setting up two-step sign-in; returns the secret to add to an authenticator app.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The setup is started.', content: new OA\JsonContent(ref: '#/components/schemas/TwoFactorSetup')),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: '#/components/responses/Unauthenticated'),
        new OA\Response(response: Response::HTTP_FORBIDDEN, description: 'The member is not in the company named, or its plan has no two-step sign-in.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company named is unknown.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_CONFLICT, description: 'Two-step sign-in is already on.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Post(
    path: '/api/v1/auth/2fa/confirm',
    operationId: 'confirmTwoFactor',
    security: [['sanctum' => []]],
    summary: 'Turn two-step sign-in on with a first code; returns the recovery codes.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'Two-step sign-in is on.', content: new OA\JsonContent(ref: '#/components/schemas/RecoveryCodes')),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: '#/components/responses/Unauthenticated'),
        new OA\Response(response: Response::HTTP_FORBIDDEN, description: 'The member is not in the company named, or its plan has no two-step sign-in.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company named is unknown.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, no setup was started, or the code is wrong.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Delete(
    path: '/api/v1/auth/2fa',
    operationId: 'disableTwoFactor',
    security: [['sanctum' => []]],
    summary: 'Turn two-step sign-in off, after checking the password.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'Two-step sign-in is off.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, description: 'Not signed in, or the password is wrong.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, or two-step sign-in is not on.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Post(
    path: '/api/v1/auth/2fa/recovery-codes',
    operationId: 'regenerateRecoveryCodes',
    security: [['sanctum' => []]],
    summary: 'Replace the recovery codes, after checking the password.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The new recovery codes; the old ones no longer work.', content: new OA\JsonContent(ref: '#/components/schemas/RecoveryCodes')),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, description: 'Not signed in, or the password is wrong.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, or two-step sign-in is not on.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Schema(
    schema: 'TwoFactorSetup',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['otpauth_uri', 'secret'],
            properties: [
                new OA\Property(property: 'otpauth_uri', type: 'string'),
                new OA\Property(property: 'secret', type: 'string'),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'RecoveryCodes',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['recovery_codes'],
            properties: [new OA\Property(property: 'recovery_codes', type: 'array', items: new OA\Items(type: 'string'))],
            type: 'object',
        ),
    ],
    type: 'object',
)]
class TwoFactorPaths {}
