<?php

namespace App\Companies\Memberships\IO\Http\OpenApi;

use OpenApi\Attributes as OA;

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
    public const string MEMBERSHIP = '#/components/schemas/Membership';

    public const string MEMBERSHIP_ECHO = '#/components/schemas/MembershipEcho';
}
