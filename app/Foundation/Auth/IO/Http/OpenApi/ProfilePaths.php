<?php

namespace App\Foundation\Auth\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

#[OA\Get(
    path: '/api/v1/me',
    operationId: 'getProfile',
    security: [['sanctum' => []]],
    summary: 'Read the signed-in member\'s own profile.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The profile.', content: new OA\JsonContent(ref: '#/components/schemas/Profile')),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: '#/components/responses/Unauthenticated'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Put(
    path: '/api/v1/me',
    operationId: 'updateProfile',
    security: [['sanctum' => []]],
    summary: 'Change the signed-in member\'s name and language.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The profile as it now stands.', content: new OA\JsonContent(ref: '#/components/schemas/Profile')),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: '#/components/responses/Unauthenticated'),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: '#/components/responses/ValidationFailed'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Get(
    path: '/api/v1/me/companies',
    operationId: 'listMyCompanies',
    security: [['sanctum' => []]],
    summary: 'List the companies the signed-in member belongs to.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'Each company, with the member\'s role in it.', content: new OA\JsonContent(ref: '#/components/schemas/MyCompanies')),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: '#/components/responses/Unauthenticated'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Put(
    path: '/api/v1/me/default-company',
    operationId: 'setDefaultCompany',
    security: [['sanctum' => []]],
    summary: 'Choose the company the member lands in after signing in.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The default company is set.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: '#/components/responses/Unauthenticated'),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: '#/components/responses/ValidationFailed'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Delete(
    path: '/api/v1/me/default-company',
    operationId: 'clearDefaultCompany',
    security: [['sanctum' => []]],
    summary: 'Clear the member\'s default company.',
    tags: ['Auth'],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'There is no default company.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: '#/components/responses/Unauthenticated'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Schema(
    schema: 'Profile',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['id', 'name', 'email', 'email_verified', 'locale', 'two_factor_enabled', 'google_linked', 'default_company_id', 'last_logged_at', 'created_at'],
            properties: [
                new OA\Property(property: 'id', type: 'string'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'email', type: 'string'),
                new OA\Property(property: 'email_verified', type: 'boolean'),
                new OA\Property(property: 'locale', type: 'string', enum: ['en', 'si', 'ta']),
                new OA\Property(property: 'two_factor_enabled', type: 'boolean'),
                new OA\Property(property: 'google_linked', type: 'boolean'),
                new OA\Property(property: 'default_company_id', type: 'string', nullable: true),
                new OA\Property(property: 'last_logged_at', type: 'string', format: 'date-time', nullable: true),
                new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'MyCompanies',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            type: 'array',
            items: new OA\Items(
                required: ['id', 'name', 'role', 'plan', 'status', 'is_default', 'onboarding', 'joined_at'],
                properties: [
                    new OA\Property(property: 'id', type: 'string'),
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(
                        property: 'role',
                        required: ['code', 'name'],
                        properties: [
                            new OA\Property(property: 'code', type: 'string'),
                            new OA\Property(property: 'name', type: 'string'),
                        ],
                        type: 'object',
                    ),
                    new OA\Property(property: 'plan', type: 'string', nullable: true),
                    new OA\Property(property: 'status', type: 'string'),
                    new OA\Property(property: 'is_default', type: 'boolean'),
                    new OA\Property(
                        property: 'onboarding',
                        required: ['completed', 'skipped'],
                        properties: [
                            new OA\Property(property: 'completed', type: 'boolean'),
                            new OA\Property(property: 'skipped', type: 'boolean'),
                        ],
                        type: 'object',
                    ),
                    new OA\Property(property: 'joined_at', type: 'string', format: 'date-time'),
                ],
                type: 'object',
            ),
        ),
    ],
    type: 'object',
)]
class ProfilePaths {}
