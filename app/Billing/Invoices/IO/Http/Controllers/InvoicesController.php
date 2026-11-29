<?php

namespace App\Billing\Invoices\IO\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Billing\Invoices\IO\Http\Resources\InvoiceCollection;
use App\Billing\Invoices\UseCases\Commands\ListInvoicesCommand;
use App\Billing\Invoices\UseCases\Commands\DownloadInvoiceReceiptCommand;
use App\Billing\Invoices\UseCases\Repositories\InvoiceRepositoryInterface;
use App\Billing\Invoices\UseCases\Interactors\DownloadInvoiceReceiptInteractor;

/**
 * The tenant invoice read surface — the invoice list (UC-1-120) and the
 * receipt download (UC-1-121). The delivery layer translates the request and
 * presents the result; the receipt's state guards + rendering live in the
 * interactor (conv-plan §2.15-B chain — Chamil's s135 ruling supersedes the
 * s129 I1 controller-direct blessing for this action).
 */
class InvoicesController
{
    public function __construct(private readonly InvoiceRepositoryInterface $invoiceRepository) {}

    public function index(Request $request): InvoiceCollection
    {
        $listInvoicesCommand = ListInvoicesCommand::fromQuery($request);

        return new InvoiceCollection(
            $this->invoiceRepository->listForCompany($request->company()->getKey(), $listInvoicesCommand)
        );
    }

    public function receipt(Request $request, string $invoiceId, DownloadInvoiceReceiptInteractor $downloadInvoiceReceiptInteractor): Response
    {
        $invoiceReceiptPdf = $downloadInvoiceReceiptInteractor->execute(DownloadInvoiceReceiptCommand::validateAndCreate([
            'company' => $request->company(),
            'invoice' => $invoiceId,
        ]));

        // Manual binary headers per the LD ICS-feed idiom — regenerated on
        // demand, nothing persisted (R3; api-1-invoices §4.5).
        return response($invoiceReceiptPdf->bytes, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$invoiceReceiptPdf->fileName().'"',
        ]);
    }
}
