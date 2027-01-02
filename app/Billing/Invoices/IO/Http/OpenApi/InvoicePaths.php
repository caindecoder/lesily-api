<?php

namespace App\Billing\Invoices\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\Pagination;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\CompanyContext;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Get(
    path: '/api/v1/invoices',
    operationId: 'listInvoices',
    security: [['sanctum' => []]],
    summary: "List the company's invoices a page at a time, newest first unless sorted otherwise.",
    tags: ['Billing'],
    parameters: [new OA\Parameter(ref: CompanyContext::REF)],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'One page of invoices.', content: new OA\JsonContent(ref: InvoicePaths::INVOICES)),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, ref: ErrorResponses::VALIDATION_FAILED),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Get(
    path: '/api/v1/invoices/{invoiceId}/receipt',
    operationId: 'downloadInvoiceReceipt',
    security: [['sanctum' => []]],
    summary: "Download a paid or refunded invoice's receipt as a PDF.",
    tags: ['Billing'],
    parameters: [
        new OA\Parameter(ref: CompanyContext::REF),
        new OA\PathParameter(name: InvoicePaths::INVOICE_ID, description: 'The invoice.', schema: new OA\Schema(type: 'string')),
    ],
    responses: [
        new OA\Response(
            response: Response::HTTP_OK,
            description: 'The receipt, sent as the attachment receipt-{invoice number}.pdf.',
            content: new OA\MediaType(mediaType: 'application/pdf', schema: new OA\Schema(type: 'string', contentMediaType: 'application/pdf')),
        ),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company named is unknown, or the invoice is not one of its invoices.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_CONFLICT, description: 'The invoice is not paid or refunded (current_status says which it is), or a dispute has been filed on it.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
        new OA\Response(response: Response::HTTP_SERVICE_UNAVAILABLE, description: 'The receipt cannot be made just now; its Retry-After header says when to ask again.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
    ],
)]
#[OA\Schema(
    schema: 'Invoices',
    description: "One page of the company's invoices.",
    required: ['data', 'meta'],
    properties: [
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: InvoicePaths::INVOICE)),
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
    schema: 'Invoice',
    description: 'An invoice.',
    required: ['id', 'number', 'issued_at', 'due_at', 'status', 'amount_cents', 'currency', 'has_dispute'],
    properties: [
        new OA\Property(property: 'id', type: 'string'),
        new OA\Property(property: 'number', type: 'string'),
        new OA\Property(property: 'issued_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'due_at', type: 'string', format: 'date'),
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'paid', 'failed', 'refunded', 'voided']),
        new OA\Property(property: 'amount_cents', type: 'integer'),
        new OA\Property(property: 'currency', type: 'string'),
        new OA\Property(property: 'has_dispute', description: 'Whether a dispute has been filed on the invoice.', type: 'boolean'),
    ],
    type: 'object',
)]
class InvoicePaths
{
    protected const string INVOICES = '#/components/schemas/Invoices';

    protected const string INVOICE = '#/components/schemas/Invoice';

    protected const string INVOICE_ID = 'invoiceId';
}
