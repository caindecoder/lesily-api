<?php

namespace App\Foundation\Auth\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

#[OA\Post(
    path: '/api/v1/auth/logout',
    operationId: 'logOut',
    security: [['sanctum' => []]],
    summary: 'End the session the request was made with.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The session is ended.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: '#/components/responses/Unauthenticated'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Post(
    path: '/api/v1/auth/logout-all',
    operationId: 'logOutOtherSessions',
    security: [['sanctum' => []]],
    summary: 'End every session of the signed-in member but the one the request was made with, after checking their password.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'Every other session is ended; tokens_revoked counts them.', content: new OA\JsonContent(ref: '#/components/schemas/SessionsEnded')),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, description: 'Not signed in, or the password is wrong.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: '#/components/responses/ValidationFailed'),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Get(
    path: '/api/v1/me/sessions',
    operationId: 'listSessions',
    security: [['sanctum' => []]],
    summary: 'List the signed-in member\'s live sessions.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The live sessions, the current one flagged.', content: new OA\JsonContent(ref: '#/components/schemas/Sessions')),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: '#/components/responses/Unauthenticated'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Delete(
    path: '/api/v1/me/sessions/{tokenId}',
    operationId: 'revokeSession',
    security: [['sanctum' => []]],
    summary: 'End one of the signed-in member\'s sessions.',
    tags: ['Auth'],
    parameters: [new OA\PathParameter(name: 'tokenId', description: 'The session\'s id, as the session list gives it.', schema: new OA\Schema(type: 'integer'))],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The session is ended.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: '#/components/responses/Unauthenticated'),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The member has no such session.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Schema(
    schema: 'SessionsEnded',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['tokens_revoked'],
            properties: [new OA\Property(property: 'tokens_revoked', type: 'integer')],
            type: 'object',
        ),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'Sessions',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            type: 'array',
            items: new OA\Items(
                required: ['token_id', 'device_name', 'last_used_at', 'current_session'],
                properties: [
                    new OA\Property(property: 'token_id', type: 'integer'),
                    new OA\Property(property: 'device_name', type: 'string'),
                    new OA\Property(property: 'last_used_at', type: 'string', format: 'date-time', nullable: true),
                    new OA\Property(property: 'current_session', type: 'boolean'),
                ],
                type: 'object',
            ),
        ),
    ],
    type: 'object',
)]
class SessionPaths {}
