<?php

namespace App\Foundation\Auth\IO\Filament\Concerns;

use App\Models\User;
use Filament\Schemas\Schema;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use App\Foundation\AuditTrail\Values\RequestOrigin;

trait ActsAsTheSignedInStaffMember
{
    protected function platformAdmin(): User
    {
        /** @var User */
        return Filament::auth()->user();
    }

    protected function requestOrigin(): RequestOrigin
    {
        return RequestOrigin::fromRequest(request());
    }

    protected function notifyRefusal(string $message): void
    {
        Notification::make()->title($message)->danger()->send();
    }

    protected function notifySuccess(string $title): void
    {
        Notification::make()->title($title)->success()->send();
    }

    protected function onTheActionForm(ValidationException $validationException): ValidationException
    {
        /** @var Schema $schema */
        $schema = $this->getMountedActionSchema();
        $statePath = $schema->getStatePath();

        return ValidationException::withMessages(collect($validationException->errors())
            ->mapWithKeys(fn (array $messages, string $key): array => [$statePath.'.'.$key => $messages])
            ->all());
    }
}
