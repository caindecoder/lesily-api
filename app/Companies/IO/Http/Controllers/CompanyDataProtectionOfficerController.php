<?php

namespace App\Companies\IO\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\IO\Http\Resources\DataProtectionOfficerResource;
use App\Companies\UseCases\Commands\SetDataProtectionOfficerCommand;
use App\Companies\UseCases\Commands\RemoveDataProtectionOfficerCommand;
use App\Companies\UseCases\Interactors\SetDataProtectionOfficerInteractor;
use App\Companies\UseCases\Interactors\RemoveDataProtectionOfficerInteractor;

class CompanyDataProtectionOfficerController
{
    public function show(Request $request): DataProtectionOfficerResource
    {
        $companyDataProtectionOfficer = $request->company()->dataProtectionOfficer ?? throw new ModelNotFoundException;

        return new DataProtectionOfficerResource($companyDataProtectionOfficer);
    }

    public function update(Request $request, SetDataProtectionOfficerInteractor $setDataProtectionOfficerInteractor): DataProtectionOfficerResource
    {
        $companyDataProtectionOfficer = $setDataProtectionOfficerInteractor->execute(SetDataProtectionOfficerCommand::fromRequest($request), RequestOrigin::fromRequest($request));

        return new DataProtectionOfficerResource($companyDataProtectionOfficer);
    }

    public function destroy(Request $request, RemoveDataProtectionOfficerInteractor $removeDataProtectionOfficerInteractor): Response
    {
        $removeDataProtectionOfficerCommand = RemoveDataProtectionOfficerCommand::validateAndCreate([
            'company' => $request->company(),
            'removedBy' => $request->user(),
        ]);

        $removeDataProtectionOfficerInteractor->execute($removeDataProtectionOfficerCommand, RequestOrigin::fromRequest($request));

        return response()->noContent();
    }
}
