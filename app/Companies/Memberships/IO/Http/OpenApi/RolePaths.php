<?php

namespace App\Companies\Memberships\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\CompanyContext;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Get(
    path: '/api/v1/roles',
    operationId: 'listRoles',
    security: [['sanctum' => []]],
    summary: 'List the roles a member can be given, each with its permissions and how many members hold it.',
    tags: ['Memberships'],
    parameters: [new OA\Parameter(ref: CompanyContext::REF)],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The roles, in their display order.', content: new OA\JsonContent(ref: RolePaths::ROLES)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'Roles',
    description: 'The roles a member can be given.',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            type: 'array',
            items: new OA\Items(
                required: ['id', 'code', 'name', 'description', 'scope', 'is_assignable', 'is_system', 'sort_order', 'permissions', 'permissions_count', 'members_count'],
                properties: [
                    new OA\Property(property: 'id', type: 'string'),
                    new OA\Property(property: 'code', type: 'string'),
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(property: 'description', type: ['string', 'null']),
                    new OA\Property(property: 'scope', type: 'string'),
                    new OA\Property(property: 'is_assignable', type: 'boolean'),
                    new OA\Property(property: 'is_system', type: 'boolean'),
                    new OA\Property(property: 'sort_order', type: 'integer'),
                    new OA\Property(
                        property: 'permissions',
                        type: 'array',
                        items: new OA\Items(
                            required: ['id', 'code', 'name', 'description', 'module'],
                            properties: [
                                new OA\Property(property: 'id', type: 'string'),
                                new OA\Property(property: 'code', type: 'string'),
                                new OA\Property(property: 'name', type: 'string'),
                                new OA\Property(property: 'description', type: ['string', 'null']),
                                new OA\Property(property: 'module', type: 'string'),
                            ],
                            type: 'object',
                        ),
                    ),
                    new OA\Property(property: 'permissions_count', type: 'integer'),
                    new OA\Property(property: 'members_count', description: 'The members of the company who hold the role.', type: 'integer'),
                ],
                type: 'object',
            ),
        ),
    ],
    type: 'object',
)]
class RolePaths
{
    protected const string ROLES = '#/components/schemas/Roles';
}
