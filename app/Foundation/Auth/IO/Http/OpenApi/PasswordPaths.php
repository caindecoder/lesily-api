<?php

namespace App\Foundation\Auth\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

#[OA\Post(
    path: '/api/v1/auth/forgot-password',
    operationId: 'requestPasswordReset',
    summary: 'Send a password reset link to an email, if it belongs to a member.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The request is taken; a link is sent when the email belongs to a member.'),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: '#/components/responses/ValidationFailed'),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Post(
    path: '/api/v1/auth/reset-password',
    operationId: 'resetPassword',
    summary: 'Set a new password with a reset link\'s token.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The password is changed.'),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, or the reset link is not valid.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Put(
    path: '/api/v1/me/password',
    operationId: 'changePassword',
    security: [['sanctum' => []]],
    summary: 'Change the signed-in member\'s password.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The password is changed.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, description: 'Not signed in, or the current password is wrong.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_CONFLICT, description: 'A request with this idempotency key is still running, or the key was used for another request.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, or no idempotency key was sent.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
        new OA\Response(response: Response::HTTP_SERVICE_UNAVAILABLE, description: 'The idempotency store could not be reached; try again.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope')),
    ],
)]
class PasswordPaths {}
