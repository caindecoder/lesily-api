<?php

namespace App\Foundation\Auth\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

#[OA\Post(
    path: '/api/v1/me/google',
    operationId: 'linkGoogleAccount',
    security: [['sanctum' => []]],
    summary: 'Link a Google account to the signed-in member, for Google sign-in.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The Google account is linked.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, description: 'Not signed in, or Google did not accept the token.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_FORBIDDEN, description: 'The Google email is not the member\'s, or the plan has no Google sign-in.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_CONFLICT, description: 'A Google account is already linked or the account is someone else\'s, or the idempotency key is in use or was used for another request.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, or no idempotency key was sent.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
        new OA\Response(response: Response::HTTP_SERVICE_UNAVAILABLE, description: 'Google or the idempotency store could not be reached; try again.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
    ],
)]
#[OA\Delete(
    path: '/api/v1/me/google',
    operationId: 'unlinkGoogleAccount',
    security: [['sanctum' => []]],
    summary: 'Unlink the member\'s Google account, after checking their password.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The Google account is unlinked.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, description: 'Not signed in, or the password is wrong.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_CONFLICT, description: 'The idempotency key is in use, or was used for another request.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, no idempotency key was sent, or no Google account is linked.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
        new OA\Response(response: Response::HTTP_SERVICE_UNAVAILABLE, description: 'The idempotency store could not be reached; try again.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
    ],
)]
class GoogleAccountPaths {}
