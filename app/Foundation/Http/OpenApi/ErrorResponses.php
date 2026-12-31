<?php

namespace App\Foundation\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Response(
    response: 'Unauthenticated',
    description: 'No token was sent, or the token is not valid.',
    content: new OA\JsonContent(ref: ErrorEnvelope::REF),
)]
#[OA\Response(
    response: 'ValidationFailed',
    description: 'The request was refused; errors names each field it got wrong.',
    content: new OA\JsonContent(ref: ErrorEnvelope::REF),
)]
#[OA\Response(
    response: 'RateLimited',
    description: 'Too many requests; retry_after says when to ask again.',
    content: new OA\JsonContent(ref: ErrorEnvelope::REF),
)]
#[OA\Response(
    response: 'ServerError',
    description: 'The request failed on the server.',
    content: new OA\JsonContent(ref: ErrorEnvelope::REF),
)]
class ErrorResponses
{
    public const string UNAUTHENTICATED = '#/components/responses/Unauthenticated';

    public const string VALIDATION_FAILED = '#/components/responses/ValidationFailed';

    public const string RATE_LIMITED = '#/components/responses/RateLimited';

    public const string SERVER_ERROR = '#/components/responses/ServerError';
}
