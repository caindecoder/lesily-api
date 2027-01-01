<?php

namespace App\Foundation\Health\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Get(
    path: '/api/health',
    operationId: 'getHealth',
    summary: 'Report whether the API and the services it needs are up.',
    tags: ['Health'],
    responses: [
        new OA\Response(
            response: Response::HTTP_OK,
            description: 'Every subsystem is up.',
            content: new OA\JsonContent(ref: '#/components/schemas/HealthReport'),
        ),
        new OA\Response(
            response: Response::HTTP_SERVICE_UNAVAILABLE,
            description: 'At least one subsystem is down.',
            content: new OA\JsonContent(ref: '#/components/schemas/HealthReport'),
        ),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'HealthReport',
    required: ['status', 'checked_at', 'subsystems'],
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['healthy', 'unhealthy']),
        new OA\Property(property: 'checked_at', type: 'string', format: 'date-time'),
        new OA\Property(
            property: 'subsystems',
            required: ['app', 'database', 'redis', 'queue'],
            properties: [
                new OA\Property(property: 'app', type: 'string', enum: ['up', 'down']),
                new OA\Property(property: 'database', type: 'string', enum: ['up', 'down']),
                new OA\Property(property: 'redis', type: 'string', enum: ['up', 'down']),
                new OA\Property(property: 'queue', type: 'string', enum: ['up', 'down']),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
class HealthPaths {}
