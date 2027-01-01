<?php

namespace App\Companies\Memberships\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\Pagination;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\CompanyContext;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Get(
    path: '/api/v1/memberships',
    operationId: 'listMemberships',
    security: [['sanctum' => []]],
    summary: 'List the company\'s roster: its members and the people invited, a page at a time.',
    tags: ['Memberships'],
    parameters: [new OA\Parameter(ref: CompanyContext::REF)],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'A page of the roster.', content: new OA\JsonContent(ref: MembershipPaths::MEMBERSHIPS)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: ErrorResponses::VALIDATION_FAILED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Patch(
    path: MembershipPaths::MEMBERSHIP_PATH,
    operationId: 'changeMembershipRole',
    security: [['sanctum' => []]],
    summary: 'Change a member\'s role.',
    tags: ['Memberships'],
    parameters: [
        new OA\Parameter(ref: CompanyContext::REF),
        new OA\PathParameter(name: MembershipPaths::MEMBERSHIP_ID, description: MembershipPaths::MEMBERSHIP_ID_TEXT, schema: new OA\Schema(type: 'string')),
    ],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The member\'s roster row with the new role.', content: new OA\JsonContent(ref: MembershipPaths::MEMBERSHIP_ECHO)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company named or the membership is unknown.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_CONFLICT, description: 'Another change to the same membership is in progress.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'A field is wrong, the member is yourself, or the member is the owner.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Delete(
    path: MembershipPaths::MEMBERSHIP_PATH,
    operationId: 'removeMembership',
    security: [['sanctum' => []]],
    summary: 'Remove a member from the company.',
    tags: ['Memberships'],
    parameters: [
        new OA\Parameter(ref: CompanyContext::REF),
        new OA\PathParameter(name: MembershipPaths::MEMBERSHIP_ID, description: MembershipPaths::MEMBERSHIP_ID_TEXT, schema: new OA\Schema(type: 'string')),
    ],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The member is removed.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company named or the membership is unknown.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_CONFLICT, description: 'Another change to the same membership is in progress.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'The member is yourself or the owner.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'Memberships',
    description: 'A page of the company roster.',
    required: ['data', 'meta'],
    properties: [
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: MembershipPaths::MEMBERSHIP)),
        new OA\Property(
            property: 'meta',
            required: ['pagination'],
            properties: [new OA\Property(property: 'pagination', ref: Pagination::REF)],
            type: 'object',
        ),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'Membership',
    description: 'A row of the company roster: an active member, or a person invited and not yet joined.',
    required: ['id', 'user', 'role', 'status', 'invited_at', 'last_active_at'],
    properties: [
        new OA\Property(property: 'id', description: 'The membership\'s id, or the invitation\'s for an invited row.', type: 'string'),
        new OA\Property(
            property: 'user',
            required: ['id', 'name', 'email'],
            properties: [
                new OA\Property(property: 'id', description: 'Null until the person joins.', type: ['string', 'null']),
                new OA\Property(property: 'name', description: 'Null until the person joins.', type: ['string', 'null']),
                new OA\Property(property: 'email', type: 'string'),
            ],
            type: 'object',
        ),
        new OA\Property(
            property: 'role',
            required: ['code', 'name'],
            properties: [
                new OA\Property(property: 'code', type: 'string'),
                new OA\Property(property: 'name', type: 'string'),
            ],
            type: 'object',
        ),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'invited']),
        new OA\Property(property: 'invited_at', description: 'When the person was invited; null on an active row.', type: ['string', 'null'], format: 'date-time'),
        new OA\Property(property: 'last_active_at', description: 'When the member was last active; not recorded yet, so always null.', type: ['string', 'null'], format: 'date-time'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'MembershipEcho',
    description: 'One roster row, as it stands after the change.',
    required: ['data'],
    properties: [new OA\Property(property: 'data', ref: MembershipPaths::MEMBERSHIP)],
    type: 'object',
)]
class MembershipPaths
{
    protected const string MEMBERSHIP = '#/components/schemas/Membership';

    public const string MEMBERSHIP_ECHO = '#/components/schemas/MembershipEcho';

    protected const string MEMBERSHIPS = '#/components/schemas/Memberships';

    protected const string MEMBERSHIP_PATH = '/api/v1/memberships/{membershipId}';

    protected const string MEMBERSHIP_ID = 'membershipId';

    protected const string MEMBERSHIP_ID_TEXT = 'The membership\'s id.';
}
