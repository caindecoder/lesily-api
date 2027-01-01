<?php

namespace App\Companies\Memberships\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\CompanyContext;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Post(
    path: '/api/v1/invitations',
    operationId: 'inviteUser',
    security: [['sanctum' => []]],
    summary: 'Invite a person by email to join the company under a role.',
    tags: ['Memberships'],
    parameters: [new OA\Parameter(ref: CompanyContext::REF)],
    responses: [
        new OA\Response(response: Response::HTTP_CREATED, description: 'The invitation is sent.', content: new OA\JsonContent(ref: InvitationPaths::INVITATION)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, or the person is already a member or already invited.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: ErrorResponses::RATE_LIMITED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Post(
    path: '/api/v1/invitations/bulk',
    operationId: 'bulkInviteUsers',
    security: [['sanctum' => []]],
    summary: 'Invite up to twenty people at once; a person already a member or invited is skipped.',
    tags: ['Memberships'],
    parameters: [new OA\Parameter(ref: CompanyContext::REF)],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'Each row sent or skipped, in the order given.', content: new OA\JsonContent(ref: InvitationPaths::BULK_INVITATION_RESULTS)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: ErrorResponses::VALIDATION_FAILED),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: ErrorResponses::RATE_LIMITED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Post(
    path: '/api/v1/invitations/{invitationId}/resend',
    operationId: 'resendInvitation',
    security: [['sanctum' => []]],
    summary: 'Send a pending invitation again with a new link and a new expiry.',
    tags: ['Memberships'],
    parameters: [
        new OA\Parameter(ref: CompanyContext::REF),
        new OA\PathParameter(name: InvitationPaths::INVITATION_ID, description: InvitationPaths::INVITATION_ID_TEXT, schema: new OA\Schema(type: 'string')),
    ],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The invitation is sent again.', content: new OA\JsonContent(ref: InvitationPaths::INVITATION)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company named or the invitation is unknown.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'The invitation is no longer pending: accepted, revoked or expired.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: ErrorResponses::RATE_LIMITED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Delete(
    path: '/api/v1/invitations/{invitationId}',
    operationId: 'revokeInvitation',
    security: [['sanctum' => []]],
    summary: 'Revoke a pending invitation, with an optional reason.',
    tags: ['Memberships'],
    parameters: [
        new OA\Parameter(ref: CompanyContext::REF),
        new OA\PathParameter(name: InvitationPaths::INVITATION_ID, description: InvitationPaths::INVITATION_ID_TEXT, schema: new OA\Schema(type: 'string')),
    ],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The invitation is revoked.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company named or the invitation is unknown.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'The reason is too long, or the invitation is no longer pending.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'Invitation',
    description: 'An invitation sent to a person.',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['id', 'email', 'role', 'expires_at'],
            properties: [
                new OA\Property(property: 'id', type: 'string'),
                new OA\Property(property: 'email', type: 'string'),
                new OA\Property(property: 'role', description: 'The code of the role the person joins under.', type: 'string'),
                new OA\Property(property: 'expires_at', type: 'string', format: 'date-time'),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'BulkInvitationResults',
    description: 'What happened to each row of a bulk invitation.',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            type: 'array',
            items: new OA\Items(
                required: ['email', 'role_code', 'status', 'error_code', 'message'],
                properties: [
                    new OA\Property(property: 'email', type: 'string'),
                    new OA\Property(property: 'role_code', type: 'string'),
                    new OA\Property(property: 'status', type: 'string', enum: ['sent', 'skipped']),
                    new OA\Property(property: 'error_code', description: 'Why the row was skipped; null when it was sent.', type: ['string', 'null']),
                    new OA\Property(property: 'message', description: 'The reason in words; null when the row was sent.', type: ['string', 'null']),
                ],
                type: 'object',
            ),
        ),
    ],
    type: 'object',
)]
class InvitationPaths
{
    protected const string INVITATION = '#/components/schemas/Invitation';

    protected const string BULK_INVITATION_RESULTS = '#/components/schemas/BulkInvitationResults';

    protected const string INVITATION_ID = 'invitationId';

    protected const string INVITATION_ID_TEXT = 'The invitation\'s id.';
}
