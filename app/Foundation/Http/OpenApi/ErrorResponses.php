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
    response: 'CompanyRefused',
    description: 'The member is not in the company, has not accepted the current policies, or their role lacks the permission; error_code says which.',
    content: new OA\JsonContent(ref: ErrorEnvelope::REF),
)]
#[OA\Response(
    response: 'CompanyNotFound',
    description: 'The company named is unknown.',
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

    public const string COMPANY_REFUSED = '#/components/responses/CompanyRefused';

    public const string COMPANY_NOT_FOUND = '#/components/responses/CompanyNotFound';

    public const string SERVER_ERROR = '#/components/responses/ServerError';
}
