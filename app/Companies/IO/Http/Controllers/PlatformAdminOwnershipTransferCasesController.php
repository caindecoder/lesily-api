<?php

namespace App\Companies\IO\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\UseCases\Commands\OpenOwnershipTransferCaseCommand;
use App\Companies\IO\Http\Resources\OwnershipTransferCaseAdminResource;
use App\Companies\UseCases\Commands\RejectOwnershipTransferCaseCommand;
use App\Companies\UseCases\Commands\VerifyOwnershipTransferCaseCommand;
use App\Companies\UseCases\Commands\ExecuteOwnershipTransferCaseCommand;
use App\Companies\IO\Http\Resources\OwnershipTransferCaseAdminCollection;
use App\Companies\UseCases\Interactors\OpenOwnershipTransferCaseInteractor;
use App\Companies\UseCases\Commands\ReviewOwnershipTransferCaseQueueCommand;
use App\Companies\UseCases\Interactors\RejectOwnershipTransferCaseInteractor;
use App\Companies\UseCases\Interactors\VerifyOwnershipTransferCaseInteractor;
use App\Companies\UseCases\Commands\ReviewOwnershipTransferCaseAsAdminCommand;
use App\Companies\UseCases\Interactors\ExecuteOwnershipTransferCaseInteractor;
use App\Companies\UseCases\Interactors\ReviewOwnershipTransferCaseQueueInteractor;
use App\Companies\UseCases\Interactors\ReviewOwnershipTransferCaseAsAdminInteractor;

/**
 * The platform-admin ownership-transfer case surface (slice-11R spec §3).
 * Cross-tenant by design: auth:sanctum + platform.admin only — no
 * auth.company, no permission gate (EnsurePermission needs a company context
 * this family deliberately lacks). Non-allowlisted callers are 404ed by the
 * middleware before any method here runs.
 */
class PlatformAdminOwnershipTransferCasesController
{
    public function index(Request $request, ReviewOwnershipTransferCaseQueueInteractor $reviewOwnershipTransferCaseQueueInteractor): JsonResponse
    {
        /** @var User $platformAdmin */
        $platformAdmin = $request->user();

        $ownershipTransferCases = $reviewOwnershipTransferCaseQueueInteractor->execute(
            ReviewOwnershipTransferCaseQueueCommand::fromQuery($request),
            $platformAdmin,
            RequestOrigin::fromRequest($request),
        );

        return (new OwnershipTransferCaseAdminCollection($ownershipTransferCases))->response($request);
    }

    public function show(string $caseId, Request $request, ReviewOwnershipTransferCaseAsAdminInteractor $reviewOwnershipTransferCaseAsAdminInteractor): OwnershipTransferCaseAdminResource
    {
        /** @var User $platformAdmin */
        $platformAdmin = $request->user();

        $reviewOwnershipTransferCaseAsAdminCommand = ReviewOwnershipTransferCaseAsAdminCommand::validateAndCreate(['case' => $caseId]);

        return new OwnershipTransferCaseAdminResource($reviewOwnershipTransferCaseAsAdminInteractor->execute(
            $reviewOwnershipTransferCaseAsAdminCommand,
            $platformAdmin,
            RequestOrigin::fromRequest($request),
        ));
    }

    public function verify(string $caseId, Request $request, VerifyOwnershipTransferCaseInteractor $verifyOwnershipTransferCaseInteractor): OwnershipTransferCaseAdminResource
    {
        /** @var User $platformAdmin */
        $platformAdmin = $request->user();

        $verifyOwnershipTransferCaseCommand = VerifyOwnershipTransferCaseCommand::validateAndCreate([
            ...$request->all(),
            'caseId' => $caseId,
        ]);

        return new OwnershipTransferCaseAdminResource($verifyOwnershipTransferCaseInteractor->execute(
            $verifyOwnershipTransferCaseCommand,
            $platformAdmin,
            RequestOrigin::fromRequest($request),
        ));
    }

    public function execute(string $caseId, Request $request, ExecuteOwnershipTransferCaseInteractor $executeOwnershipTransferCaseInteractor): OwnershipTransferCaseAdminResource
    {
        /** @var User $platformAdmin */
        $platformAdmin = $request->user();

        $executeOwnershipTransferCaseCommand = ExecuteOwnershipTransferCaseCommand::validateAndCreate([
            'caseId' => $caseId,
        ]);

        return new OwnershipTransferCaseAdminResource($executeOwnershipTransferCaseInteractor->execute(
            $executeOwnershipTransferCaseCommand,
            $platformAdmin,
            RequestOrigin::fromRequest($request),
        ));
    }

    public function reject(string $caseId, Request $request, RejectOwnershipTransferCaseInteractor $rejectOwnershipTransferCaseInteractor): OwnershipTransferCaseAdminResource
    {
        /** @var User $platformAdmin */
        $platformAdmin = $request->user();

        $rejectOwnershipTransferCaseCommand = RejectOwnershipTransferCaseCommand::validateAndCreate([
            ...$request->all(),
            'caseId' => $caseId,
        ]);

        return new OwnershipTransferCaseAdminResource($rejectOwnershipTransferCaseInteractor->execute(
            $rejectOwnershipTransferCaseCommand,
            $platformAdmin,
            RequestOrigin::fromRequest($request),
        ));
    }

    public function store(Request $request, OpenOwnershipTransferCaseInteractor $openOwnershipTransferCaseInteractor): JsonResponse
    {
        /** @var User $platformAdmin */
        $platformAdmin = $request->user();

        $ownershipTransferCase = $openOwnershipTransferCaseInteractor->execute(
            OpenOwnershipTransferCaseCommand::validateAndCreate($request),
            $platformAdmin,
            RequestOrigin::fromRequest($request),
        );

        return (new OwnershipTransferCaseAdminResource($ownershipTransferCase))
            ->response($request)
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
