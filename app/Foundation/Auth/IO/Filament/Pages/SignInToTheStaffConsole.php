<?php

namespace App\Foundation\Auth\IO\Filament\Pages;

use App\Models\User;
use Filament\Auth\Pages\Login;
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
        $isUsingARecoveryCode = filled(data_get($this->data, 'multiFactor.app.recoveryCode'));
        $user = $this->challengedUser();

        try {
            $loginResponse = parent::authenticate();
        } catch (ValidationException $validationException) {
            if ($isSubmittingTheCode) {
                $this->noteOnThePlatform(AccessEvent::LoginFailed, $this->reasonFor($validationException), $user);
            }

            throw $validationException;
        }

        if ($loginResponse === null && ! $isSubmittingTheCode && $this->isSubmittingMultiFactorChallenge()) {
            $this->noteOnThePlatform(AccessEvent::LoginChallenged, null, $this->challengedUser());
        }

        if ($loginResponse !== null && $isUsingARecoveryCode) {
            $this->noteOnThePlatform(AccessEvent::LoginSucceeded, AccessEventReason::RecoveryCode, $user);
        }

        return $loginResponse;
    }

    /** The person the code step is for, also once they may no longer enter the console. */
    protected function challengedUser(): ?User
    {
        $userId = $this->getUserUndertakingMultiFactorAuthenticationData()['identifier'] ?? null;

        return $userId === null ? null : User::query()->whereKey($userId)->first();
    }

    /** Past a right code, Filament refuses on the credentials field when the person may no longer enter the console. */
    protected function reasonFor(ValidationException $validationException): AccessEventReason
    {
        return array_key_exists('data.email', $validationException->errors())
            ? AccessEventReason::NotStaff
            : AccessEventReason::WrongTwoFactorCode;
    }

    protected function noteOnThePlatform(AccessEvent $accessEvent, ?AccessEventReason $accessEventReason, ?User $user): void
    {
        app(AccessLogRecorder::class)->noteOnThePlatform($accessEvent, $accessEventReason, $user);
    }
}
