<?php

namespace App\Companies\Memberships\IO\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Memberships\UseCases\Commands\InviteUserCommand;
use App\Companies\Memberships\IO\Http\Resources\InvitationResource;
use App\Companies\Memberships\UseCases\Commands\BulkInviteUsersCommand;
use App\Companies\Memberships\UseCases\Commands\RevokeInvitationCommand;
use App\Companies\Memberships\UseCases\Interactors\InviteUserInteractor;
use App\Companies\Memberships\IO\Http\Resources\BulkInvitationResultResource;
use App\Companies\Memberships\UseCases\Interactors\BulkInviteUsersInteractor;
use App\Companies\Memberships\UseCases\Interactors\ResendInvitationInteractor;
use App\Companies\Memberships\UseCases\Interactors\RevokeInvitationInteractor;
use App\Companies\Memberships\UseCases\Commands\ResendPendingInvitationCommand;

/**
 * The company's invitation resource — invite (UC-1-018), resend (UC-1-021), and
 * revoke (UC-1-022). Multi-action resource controller per the subscription-platform
 * convention + cd-users §5.
 */
class InvitationsController
{
    public function store(Request $request, InviteUserInteractor $inviteUserInteractor): JsonResponse
    {
        $inviteUserCommand = InviteUserCommand::validateAndCreate([...$request->all(), 'company' => $request->company()]);

        /** @var User $actor — guaranteed by auth:sanctum */
        $actor = $request->user();

        $invitation = $inviteUserInteractor->execute($inviteUserCommand, $actor, RequestOrigin::fromRequest($request));

        return (new InvitationResource($invitation))->response($request)->setStatusCode(Response::HTTP_CREATED);
    }

    public function bulkStore(Request $request, BulkInviteUsersInteractor $bulkInviteUsersInteractor): JsonResponse
    {
        $bulkInviteUsersCommand = BulkInviteUsersCommand::validateAndCreate([...$request->all(), 'company' => $request->company()]);

        /** @var User $actor — guaranteed by auth:sanctum */
        $actor = $request->user();

        $results = $bulkInviteUsersInteractor->execute($bulkInviteUsersCommand, $actor, RequestOrigin::fromRequest($request));

        return BulkInvitationResultResource::collection($results)->response($request);
    }

    public function resend(Request $request, string $invitationId, ResendInvitationInteractor $resendInvitationInteractor): JsonResponse
    {
        /** @var User $actor — guaranteed by auth:sanctum */
        $actor = $request->user();

        $resendPendingInvitationCommand = ResendPendingInvitationCommand::validateAndCreate([
            'company' => $request->company(),
            'invitationId' => $invitationId,
        ]);

        $invitation = $resendInvitationInteractor->execute($resendPendingInvitationCommand, $actor, RequestOrigin::fromRequest($request));

        return (new InvitationResource($invitation))->response($request)->setStatusCode(Response::HTTP_OK);
    }

    public function destroy(Request $request, string $invitationId, RevokeInvitationInteractor $revokeInvitationInteractor): Response
    {
        /** @var User $actor — guaranteed by auth:sanctum */
        $actor = $request->user();

        $revokeInvitationCommand = RevokeInvitationCommand::validateAndCreate([
            'company' => $request->company(),
            'invitationId' => $invitationId,
            'revokedBy' => $actor,
            'reason' => $request->input('reason'),
        ]);

        $revokeInvitationInteractor->execute($revokeInvitationCommand, RequestOrigin::fromRequest($request));

        return response()->noContent();
    }
}
