<?php

namespace App\Companies\Memberships\IO\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use App\Foundation\Auth\Support\DeviceName;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\Auth\IO\Http\Resources\LoginResource;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\Memberships\UseCases\Results\NewUserJoined;
use App\Companies\Memberships\IO\Http\Resources\MembershipResource;
use App\Companies\Memberships\UseCases\Commands\AcceptInvitationCommand;
use App\Companies\Memberships\UseCases\Interactors\AcceptInvitationInteractor;
use App\Companies\Memberships\UseCases\Repositories\CompanyUserRepositoryInterface;

/**
 * Accept a team invitation via its emailed single-use token (UC-1-019).
 * Single-action by design — the declared exception to the multi-action
 * resource-controller convention (slice §4, session 106): the accept is a
 * guest-or-authenticated capability URL, not a company-context resource action.
 * The route mounts NO auth middleware; the user is resolved optionally via the
 * sanctum guard (guest → null; R9/D7 decides who must be authenticated).
 */
class AcceptInvitationController
{
    public function __construct(private readonly CompanyUserRepositoryInterface $companyUserRepository) {}

    public function __invoke(Request $request, string $token, AcceptInvitationInteractor $acceptInvitationInteractor): JsonResponse
    {
        // The token is a route param, not body input (H6), and the device name is
        // UA-derived like register — the accept contract has no deviceName field
        // (H6): both fold into the Command payload so one shape validates it.
        $acceptInvitationCommand = AcceptInvitationCommand::validateAndCreate([
            ...$request->all(),
            'token' => $token,
            'deviceName' => DeviceName::resolve(null, $request),
        ]);

        $outcome = $acceptInvitationInteractor->execute($acceptInvitationCommand, $request->user('sanctum'), RequestOrigin::fromRequest($request));

        // New user: 201 auto-login (H5) — their session was just minted.
        if ($outcome instanceof NewUserJoined) {
            return (new LoginResource($outcome->user, $outcome->issuedSession->token, $outcome->issuedSession->expiresAt))
                ->response($request)->setStatusCode(Response::HTTP_CREATED);
        }

        // Existing user: 200, no token minted (H5). The envelope echoes the
        // activated roster row — the change-role echo's shape (R-E s112). A row
        // removed between the join and this read answers the standard 404: the
        // membership is gone, the join already stands.
        $stdClass = $this->companyUserRepository->findById($outcome->companyUser->company_id, $outcome->companyUser->getKey())
            ?? throw new ModelNotFoundException;

        return (new MembershipResource($stdClass))->response($request)->setStatusCode(Response::HTTP_OK);
    }
}
