<?php

namespace App\Billing\Subscriptions\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\CompanyContext;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Get(
    path: '/api/v1/subscription',
    operationId: 'getSubscription',
    security: [['sanctum' => []]],
    summary: "Show the company's subscription: its state, plan, trial and add-ons.",
    tags: ['Billing'],
    parameters: [new OA\Parameter(ref: CompanyContext::REF)],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: "The company's subscription.", content: new OA\JsonContent(ref: SubscriptionPaths::SUBSCRIPTION)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company named is unknown, or it has no subscription.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'Subscription',
    description: "The company's subscription.",
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['id', 'status', 'plan', 'trial_ends_at', 'add_ons', 'cancelled_at', 'ended_source', 'billing_cycle', 'period_start', 'period_end', 'next_charge_at', 'payment_method_summary', 'past_due_status'],
            properties: [
                new OA\Property(property: 'id', type: 'string'),
                new OA\Property(property: 'status', type: 'string', enum: ['trial', 'cancelled']),
                new OA\Property(property: 'plan', description: 'The plan the company is on; null until a plan is chosen.', type: ['string', 'null'], enum: ['free', 'starter', 'pro', 'enterprise', null]),
                new OA\Property(property: 'trial_ends_at', type: ['string', 'null'], format: 'date-time'),
                new OA\Property(property: 'add_ons', type: 'array', items: new OA\Items(type: 'string')),
                new OA\Property(property: 'cancelled_at', type: ['string', 'null'], format: 'date-time'),
                new OA\Property(property: 'ended_source', description: 'What ended the subscription, once it has ended.', type: ['string', 'null']),
                new OA\Property(property: 'billing_cycle', description: SubscriptionPaths::NOT_RECORDED_YET, type: 'null'),
                new OA\Property(property: 'period_start', description: SubscriptionPaths::NOT_RECORDED_YET, type: 'null'),
                new OA\Property(property: 'period_end', description: SubscriptionPaths::NOT_RECORDED_YET, type: 'null'),
                new OA\Property(property: 'next_charge_at', description: SubscriptionPaths::NOT_RECORDED_YET, type: 'null'),
                new OA\Property(property: 'payment_method_summary', description: SubscriptionPaths::NOT_RECORDED_YET, type: 'null'),
                new OA\Property(property: 'past_due_status', description: SubscriptionPaths::NOT_RECORDED_YET, type: 'null'),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
class SubscriptionPaths
{
    protected const string SUBSCRIPTION = '#/components/schemas/Subscription';

    protected const string NOT_RECORDED_YET = 'Not recorded yet, so always null; its type comes with the payment slice.';
}
