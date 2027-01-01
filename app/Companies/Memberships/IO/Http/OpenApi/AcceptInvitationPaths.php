<?php

namespace App\Companies\Memberships\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\ErrorResponses;
use App\Foundation\Auth\IO\Http\OpenApi\SignInPaths;

#[OA\Post(
    path: '/api/v1/invitations/accept/{token}',
    operationId: 'acceptInvitation',
    summary: 'Accept an invitation: a new person creates their account and is signed in; a person with an account joins the company.',
    tags: ['Memberships'],
    parameters: [new OA\PathParameter(name: 'token', description: 'The token the invitation email carries.', schema: new OA\Schema(type: 'string'))],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'A person with an account has joined; their roster row.', content: new OA\JsonContent(ref: MembershipPaths::MEMBERSHIP_ECHO)),
        new OA\Response(response: Response::HTTP_CREATED, description: 'A new person has an account, has joined and is signed in.', content: new OA\JsonContent(ref: SignInPaths::SIGNED_IN_REF)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, description: 'The invitee already has an account: sign in and send the token.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_FORBIDDEN, description: 'The signed-in account is not the one the invitation was sent to.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The membership was removed as it was joined.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_CONFLICT, description: 'Another accept of the same invitation is in progress.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, or the invitation is unknown, used, revoked or expired.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: ErrorResponses::RATE_LIMITED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
class AcceptInvitationPaths {}
