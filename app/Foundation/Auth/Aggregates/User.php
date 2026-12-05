<?php

namespace App\Foundation\Auth\Aggregates;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Crypt;
use App\Foundation\EventStore\AggregateRoot;
use App\Foundation\Auth\Events\UserEmailVerified;
use App\Foundation\Auth\Events\UserProfileUpdated;
use App\Foundation\Auth\Events\UserSignedUpAsOwner;
use App\Foundation\Auth\Events\UserCreatedFromInvitation;
use App\Foundation\Auth\UseCases\Commands\RegisterOwnerCommand;
use App\Foundation\Auth\Events\UserMembershipEmergencyContactSet;
use App\Foundation\Auth\Events\UserNotificationPreferencesChanged;
use App\Foundation\Auth\Exceptions\UserAlreadyRegisteredException;
use App\Foundation\Auth\UseCases\Commands\UpdateUserProfileCommand;
use App\Foundation\Auth\UseCases\Commands\CreateUserFromInvitationCommand;
use App\Companies\Memberships\UseCases\Commands\SetEmergencyContactCommand;
use App\Foundation\Notifications\UseCases\Commands\ChangeNotificationPreferencesCommand;

/**
 * The sole identity stream for a users row (slice C1). Owner signup is the genesis;
 * the owner pivot lands with CompanyCreated (FK chain — see CompanyProjector) while
 * membership attributes (emergency contact) ride this stream. UserMembership
 * (invite lifecycle) never creates users. UserAuthentication writes the sign-in
 * events of the same stream.
 */
class User extends AggregateRoot
{
    protected bool $registered = false;

    protected bool $verified = false;

    public function createOwner(string $companyId, RegisterOwnerCommand $registerOwnerCommand): static
    {
        if ($this->registered) {
            throw UserAlreadyRegisteredException::withId($this->uuid());
        }

        return $this->forCompany($companyId)
            ->recordThat(new UserSignedUpAsOwner(
                userId: $this->uuid(),
                companyId: $companyId,
                companyName: $registerOwnerCommand->companyName,
                email: $registerOwnerCommand->email,
                name: $registerOwnerCommand->name,
                passwordHash: Hash::make($registerOwnerCommand->password),
            ));
    }

    /**
     * The SECOND genesis (H1 session 109): an invitee with no account joins via
     * the accept link (UC-1-019). The command carries the already-hashed
     * password (the interactor hashes — slice §5); tenant-stamped with the
     * inviting company so the PDPA event-store walk can attribute why this
     * account exists.
     */
    public function createFromInvitation(CreateUserFromInvitationCommand $createUserFromInvitationCommand): static
    {
        if ($this->registered) {
            throw UserAlreadyRegisteredException::withId($this->uuid());
        }

        return $this->forCompany($createUserFromInvitationCommand->company->getKey())
            ->recordThat(new UserCreatedFromInvitation(
                userId: $this->uuid(),
                email: $createUserFromInvitationCommand->email,
                name: $createUserFromInvitationCommand->name,
                passwordHash: $createUserFromInvitationCommand->passwordHash,
            ));
    }

    public function setEmergencyContact(string $companyId, SetEmergencyContactCommand $setEmergencyContactCommand): static
    {
        return $this->forCompany($companyId)->recordThat(new UserMembershipEmergencyContactSet(
            userId: $this->uuid(),
            companyId: $companyId,
            encryptedName: Crypt::encryptString($setEmergencyContactCommand->name),
            encryptedEmail: Crypt::encryptString($setEmergencyContactCommand->email),
            encryptedPhone: Crypt::encryptString($setEmergencyContactCommand->phone),
            encryptedRelationship: Crypt::encryptString($setEmergencyContactCommand->relationship->value),
        ));
    }

    public function verifyEmail(): static
    {
        if ($this->verified) {
            return $this;
        }

        return $this->recordThat(new UserEmailVerified(
            userId: $this->uuid(),
            verifiedAt: CarbonImmutable::now(),
        ));
    }

    /**
     * Guardless with no apply (mirrors UserAuthentication::changePassword): name and locale are not aggregate
     * state (no invariant on them) — they are projected read-model columns. The interactor
     * owns the no-op comparison against the read model (the stream cannot know the current
     * locale: genesis events carry none — the initial 'en' is only a column default), so an
     * identical submit never reaches this method. Event-sourced precisely because those
     * columns are projected — a direct write would be reverted on replay.
     *
     * @param  list<string>  $changedFields
     */
    public function updateProfile(UpdateUserProfileCommand $updateUserProfileCommand, array $changedFields): static
    {
        return $this->recordThat(new UserProfileUpdated(
            userId: $this->uuid(),
            name: $updateUserProfileCommand->name,
            locale: $updateUserProfileCommand->locale->value,
            changedFields: $changedFields,
            updatedAt: CarbonImmutable::now(),
        ));
    }

    /**
     * Guardless with no apply, as updateProfile: the switches are not aggregate state. The
     * interactor compares against the stored rows and passes the types that changed.
     *
     * @param  list<string>  $changedTypes
     */
    public function changeNotificationPreferences(ChangeNotificationPreferencesCommand $changeNotificationPreferencesCommand, array $changedTypes): static
    {
        $emailSwitches = [];

        foreach ($changeNotificationPreferencesCommand->preferences as $emailPreference) {
            if (in_array($emailPreference->notificationType->value, $changedTypes, true)) {
                $emailSwitches[$emailPreference->notificationType->value] = $emailPreference->email;
            }
        }

        return $this->recordThat(new UserNotificationPreferencesChanged(
            userId: $this->uuid(),
            emailSwitches: $emailSwitches,
            changedAt: CarbonImmutable::now(),
        ));
    }

    protected function applyUserSignedUpAsOwner(UserSignedUpAsOwner $userSignedUpAsOwner): void
    {
        $this->registered = true;
    }

    protected function applyUserCreatedFromInvitation(UserCreatedFromInvitation $userCreatedFromInvitation): void
    {
        $this->registered = true;
    }

    protected function applyUserEmailVerified(UserEmailVerified $userEmailVerified): void
    {
        $this->verified = true;
    }
}
