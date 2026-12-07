<?php

namespace App\Foundation\Auth\IO\Filament\Pages;

use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Schemas\Components\Component;
use Illuminate\Validation\ValidationException;
use App\Foundation\AccessLog\Enums\AccessEvent;
use App\Foundation\AccessLog\Enums\AccessEventReason;
use App\Foundation\AccessLog\UseCases\AccessLogRecorder;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;

/**
 * Filament's sign-in page, noting the access outcomes it decides without an auth event.
 */
class SignInToTheStaffConsole extends Login
{
    public function authenticate(): ?LoginResponse
    {
        $isSubmittingTheCode = $this->isSubmittingMultiFactorChallenge();
        $isUsingARecoveryCode = data_get($this->data, 'multiFactor.app.useRecoveryCode') === true && filled(data_get($this->data, 'multiFactor.app.recoveryCode'));
        $user = $this->challengedUser();

        try {
            $loginResponse = parent::authenticate();
        } catch (ValidationException $validationException) {
            if ($isSubmittingTheCode && $this->refusesTheCode($validationException)) {
                $this->noteOnThePlatform(AccessEvent::LoginFailed, AccessEventReason::WrongTwoFactorCode, $user);
            }

            throw $validationException;
        }

        if ($loginResponse === null) {
            $this->noteTheStepWithNoResponse($isSubmittingTheCode, $user);
        } elseif ($isUsingARecoveryCode) {
            $this->noteOnThePlatform(AccessEvent::LoginSucceeded, AccessEventReason::RecoveryCode, $user);
        }

        return $loginResponse;
    }

    /** A remembered browser would skip the code on its next visit, so the console never remembers one. */
    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()->hidden();
    }

    /** Filament answers with nothing when it opens the code step or holds a try back past its limit. */
    protected function noteTheStepWithNoResponse(bool $isSubmittingTheCode, ?User $user): void
    {
        match (true) {
            $isSubmittingTheCode => $this->noteOnThePlatform(AccessEvent::RateLimited, null, $user),
            $this->isSubmittingMultiFactorChallenge() => $this->noteOnThePlatform(AccessEvent::LoginChallenged, null, $this->challengedUser()),
            default => $this->noteOnThePlatform(AccessEvent::RateLimited, null, null),
        };
    }

    /** The person the code step is for, also once they may no longer enter the console. */
    protected function challengedUser(): ?User
    {
        $userId = $this->getUserUndertakingMultiFactorAuthenticationData()['identifier'] ?? null;

        return $userId === null ? null : User::query()->whereKey($userId)->first();
    }

    /** A refusal of the credentials themselves is Filament's Failed event, which the listener notes. */
    protected function refusesTheCode(ValidationException $validationException): bool
    {
        return collect($validationException->errors())->keys()->contains(fn (string $key): bool => str_starts_with($key, 'data.multiFactor.'));
    }

    protected function noteOnThePlatform(AccessEvent $accessEvent, ?AccessEventReason $accessEventReason, ?User $user): void
    {
        app(AccessLogRecorder::class)->noteOnThePlatform($accessEvent, $accessEventReason, $user);
    }
}
