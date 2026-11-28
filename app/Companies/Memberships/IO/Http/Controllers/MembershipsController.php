<?php

namespace App\Companies\Memberships\IO\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\Memberships\IO\Http\Resources\MembershipResource;
use App\Companies\Memberships\IO\Http\Resources\MembershipCollection;
use App\Companies\Memberships\UseCases\Commands\ListMembershipsCommand;
use App\Companies\Memberships\IO\Http\Resources\EmergencyContactResource;
use App\Companies\Memberships\UseCases\Commands\ChangeMembershipRoleCommand;
use App\Companies\Memberships\UseCases\Commands\RemoveUserFromCompanyCommand;
use App\Companies\Memberships\UseCases\Commands\UpdateEmergencyContactCommand;
use App\Companies\Memberships\UseCases\Interactors\SetEmergencyContactInteractor;
use App\Companies\Memberships\UseCases\Interactors\ChangeMembershipRoleInteractor;
use App\Companies\Memberships\UseCases\Interactors\RemoveUserFromCompanyInteractor;
use App\Companies\Memberships\UseCases\Repositories\CompanyUserRepositoryInterface;

/**
 * The company's membership resource — the roster listing (UC-1-017) and
 * change-role (UC-1-023); remove (UC-1-024) joins here later in the slice.
 * Multi-action resource controller per the subscription-platform convention +
 * cd-users §5.
 */
class MembershipsController
{
    public function __construct(private readonly CompanyUserRepositoryInterface $companyUserRepository) {}

    public function index(Request $request): MembershipCollection
    {
        $listMembershipsCommand = ListMembershipsCommand::fromQuery($request);

        return new MembershipCollection(
            $this->companyUserRepository->listForCompany($request->company()->getKey(), $listMembershipsCommand)
        );
    }

    public function emergencyContact(Request $request): EmergencyContactResource
    {
        /** @var User $actor — guaranteed by auth:sanctum */
        $actor = $request->user();

        $companyUser = $this->companyUserRepository->findWithEmergencyContact($request->company()->getKey(), $actor->getKey())
            ?? throw new ModelNotFoundException;

        return new EmergencyContactResource($companyUser);
    }

    public function setEmergencyContact(Request $request, SetEmergencyContactInteractor $setEmergencyContactInteractor): EmergencyContactResource
    {
        /** @var User $actor — guaranteed by auth:sanctum */
        $actor = $request->user();

        $updateEmergencyContactCommand = UpdateEmergencyContactCommand::validateAndCreate([
            ...$request->only(['name', 'email', 'phone', 'relationship']),
            'company' => $request->company(),
            'setBy' => $actor,
        ]);

        return new EmergencyContactResource($setEmergencyContactInteractor->execute($updateEmergencyContactCommand, RequestOrigin::fromRequest($request)));
    }

    public function update(Request $request, string $membershipId, ChangeMembershipRoleInteractor $changeMembershipRoleInteractor): JsonResponse
    {
        /** @var User $actor — guaranteed by auth:sanctum */
        $actor = $request->user();
        $company = $request->company();

        $changeMembershipRoleCommand = ChangeMembershipRoleCommand::validateAndCreate([
            'company' => $company,
            'membershipId' => $membershipId,
            'roleCode' => $request->input('roleCode'),
            'changedBy' => $actor,
        ]);

        $changeMembershipRoleInteractor->execute($changeMembershipRoleCommand, RequestOrigin::fromRequest($request));

        // The 200 envelope echoes the updated roster row (R-E s112) — the same
        // aliased shape the roster lists, so the client updates in place. A row
        // removed between the write and this read answers the standard 404: the
        // membership is gone, the change already stands.
        $stdClass = $this->companyUserRepository->findById($company->getKey(), $membershipId)
            ?? throw new ModelNotFoundException;

        return (new MembershipResource($stdClass))->response($request)->setStatusCode(Response::HTTP_OK);
    }

    public function destroy(Request $request, string $membershipId, RemoveUserFromCompanyInteractor $removeUserFromCompanyInteractor): Response
    {
        /** @var User $actor — guaranteed by auth:sanctum */
        $actor = $request->user();

        $removeUserFromCompanyCommand = RemoveUserFromCompanyCommand::validateAndCreate([
            'company' => $request->company(),
            'membershipId' => $membershipId,
            'removedBy' => $actor,
        ]);

        $removeUserFromCompanyInteractor->execute($removeUserFromCompanyCommand, RequestOrigin::fromRequest($request));

        return response()->noContent();
    }
}
