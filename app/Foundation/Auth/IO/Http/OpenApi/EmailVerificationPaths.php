<?php

namespace App\Foundation\Auth\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Get(
    path: '/api/v1/auth/email/verify/{id}/{hash}',
    operationId: 'verifyEmail',
    summary: 'Confirm a member\'s email from the signed link sent to it.',
    tags: ['Auth'],
    parameters: [
        new OA\PathParameter(name: 'id', description: 'The member\'s id.', schema: new OA\Schema(type: 'string')),
        new OA\PathParameter(name: 'hash', description: 'A hash of the email the link was sent to.', schema: new OA\Schema(type: 'string')),
    ],
    responses: [
        new OA\Response(
            response: Response::HTTP_OK,
            description: 'The email is confirmed.',
            content: new OA\JsonContent(
                required: ['message'],
                properties: [new OA\Property(property: 'message', type: 'string')],
                type: 'object',
            ),
        ),
        new OA\Response(response: Response::HTTP_FORBIDDEN, description: 'The link\'s signature is not valid, or it has expired.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: ErrorResponses::RATE_LIMITED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Post(
    path: '/api/v1/auth/email/verification-notification',
    operationId: 'resendVerificationEmail',
    security: [['sanctum' => []]],
    summary: 'Send the signed-in member a new email confirmation link.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'A new link is sent, unless the email is already confirmed.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: ErrorResponses::RATE_LIMITED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
class EmailVerificationPaths {}
