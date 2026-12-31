<?php

namespace App\Foundation\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Response(
    response: 'Unauthenticated',
    description: 'No token was sent, or the token is not valid.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
)]
#[OA\Response(
    response: 'ValidationFailed',
    description: 'The request was refused; errors names each field it got wrong.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
)]
#[OA\Response(
    response: 'RateLimited',
    description: 'Too many requests; retry_after says when to ask again.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
)]
#[OA\Response(
    response: 'ServerError',
    description: 'The request failed on the server.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
)]
class ErrorResponses {}
