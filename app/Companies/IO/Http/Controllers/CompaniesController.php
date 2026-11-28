<?php

namespace App\Companies\IO\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\IO\Http\Resources\CompanyResource;
use App\Companies\UseCases\Commands\CreateCompanyCommand;
use App\Companies\UseCases\Commands\UpdateCompanyCommand;
use App\Companies\UseCases\Interactors\CreateCompanyInteractor;
use App\Companies\UseCases\Interactors\UpdateCompanyDetailsInteractor;

/**
 * The company resource — add another company (UC-1-031), details view (UC-1-032)
 * and update (UC-1-033).
 * Repository-direct read (cd-companies §5): AuthorizeCompany resolves +
 * membership-checks the company upstream, so show only shapes it; update
 * refuses immutable fields at the command whitelist then records events through
 * the Company aggregate, returning the refreshed resource.
 */
class CompaniesController
{
    public function store(Request $request, CreateCompanyInteractor $createCompanyInteractor): JsonResponse
    {
        /** @var User $actor — guaranteed by auth:sanctum */
        $actor = $request->user();

        $company = $createCompanyInteractor->execute(
            CreateCompanyCommand::validateAndCreate([...$request->all(), 'owner' => $actor]),
            RequestOrigin::fromRequest($request),
        );

        return (new CompanyResource($company))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Request $request): CompanyResource
    {
        return new CompanyResource($request->company());
    }

    public function update(Request $request, UpdateCompanyDetailsInteractor $updateCompanyDetailsInteractor): CompanyResource
    {
        $updateCompanyCommand = UpdateCompanyCommand::fromRequest($request);

        /** @var User $actor — guaranteed by auth:sanctum */
        $actor = $request->user();

        $company = $updateCompanyDetailsInteractor->execute($updateCompanyCommand, $actor, RequestOrigin::fromRequest($request));

        return new CompanyResource($company);
    }
}
