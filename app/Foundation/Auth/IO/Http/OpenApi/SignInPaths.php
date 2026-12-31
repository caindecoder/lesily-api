<?php

namespace App\Foundation\Auth\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

#[OA\Post(
    path: '/api/v1/auth/login',
    operationId: 'logIn',
    summary: 'Sign in with an email and password.',
    tags: ['Auth'],
    responses: [
        new OA\Response(
            response: Response::HTTP_OK,
            description: 'Signed in; the token is returned.',
            content: new OA\JsonContent(ref: '#/components/schemas/SignedIn'),
        ),
        new OA\Response(
            response: Response::HTTP_ACCEPTED,
            description: 'The password is right and a two-step code is now needed.',
            content: new OA\JsonContent(ref: '#/components/schemas/TwoFactorChallenge'),
        ),
        new OA\Response(
            response: Response::HTTP_UNAUTHORIZED,
            description: 'The email and password do not match.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
        new OA\Response(
            response: Response::HTTP_FORBIDDEN,
            description: 'The account is signed in on as many devices as its plan allows.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: '#/components/responses/ValidationFailed'),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Post(
    path: '/api/v1/auth/google',
    operationId: 'signInWithGoogle',
    summary: 'Sign in with a Google account linked to a member.',
    tags: ['Auth'],
    responses: [
        new OA\Response(
            response: Response::HTTP_OK,
            description: 'Signed in; the token is returned.',
            content: new OA\JsonContent(ref: '#/components/schemas/SignedIn'),
        ),
        new OA\Response(
            response: Response::HTTP_ACCEPTED,
            description: 'Google confirmed the account and a two-step code is now needed.',
            content: new OA\JsonContent(ref: '#/components/schemas/TwoFactorChallenge'),
        ),
        new OA\Response(
            response: Response::HTTP_UNAUTHORIZED,
            description: 'Google did not accept the sign-in token.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
        new OA\Response(
            response: Response::HTTP_FORBIDDEN,
            description: 'The Google email is not verified, the plan has no Google sign-in, or the device limit is reached.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
        new OA\Response(
            response: Response::HTTP_NOT_FOUND,
            description: 'No member uses this Google account.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
        new OA\Response(
            response: Response::HTTP_CONFLICT,
            description: 'The Google account is linked to someone else, or its link was removed.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: '#/components/responses/ValidationFailed'),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
        new OA\Response(
            response: Response::HTTP_SERVICE_UNAVAILABLE,
            description: 'Google could not be reached; try again shortly.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
    ],
)]
#[OA\Post(
    path: '/api/v1/auth/2fa/verify',
    operationId: 'verifyTwoFactorChallenge',
    summary: 'Finish a sign-in with its two-step code.',
    tags: ['Auth'],
    responses: [
        new OA\Response(
            response: Response::HTTP_OK,
            description: 'Signed in; the token is returned.',
            content: new OA\JsonContent(ref: '#/components/schemas/SignedIn'),
        ),
        new OA\Response(
            response: Response::HTTP_UNAUTHORIZED,
            description: 'The code is wrong.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
        new OA\Response(
            response: Response::HTTP_FORBIDDEN,
            description: 'The account is signed in on as many devices as its plan allows.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
        new OA\Response(
            response: Response::HTTP_NOT_FOUND,
            description: 'The challenge is unknown or has expired.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
        new OA\Response(
            response: Response::HTTP_CONFLICT,
            description: 'The Google link the sign-in started from was removed.',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorEnvelope'),
        ),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: '#/components/responses/ValidationFailed'),
        new OA\Response(response: Response::HTTP_TOO_MANY_REQUESTS, ref: '#/components/responses/RateLimited'),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: '#/components/responses/ServerError'),
    ],
)]
#[OA\Schema(
    schema: 'SignedIn',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['token', 'expiresAt', 'user'],
            properties: [
                new OA\Property(property: 'token', type: 'string'),
                new OA\Property(property: 'expiresAt', type: 'string', format: 'date-time', nullable: true),
                new OA\Property(
                    property: 'user',
                    required: ['id', 'name', 'email'],
                    properties: [
                        new OA\Property(property: 'id', type: 'string'),
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'email', type: 'string'),
                    ],
                    type: 'object',
                ),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'TwoFactorChallenge',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['challenge_id', 'expires_at'],
            properties: [
                new OA\Property(property: 'challenge_id', type: 'string'),
                new OA\Property(property: 'expires_at', type: 'string', format: 'date-time'),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
class SignInPaths {}
