<?php

namespace App\Foundation\Auth\IO\Filament\Concerns;

use App\Models\User;
use Filament\Schemas\Schema;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use App\Foundation\UseCases\Commands\QueryCommand;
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

    /**
     * The list command built from a page's input, its empty values left out — or
     * null after the refusal is shown, when the input is refused.
     *
     * @template TQuery of QueryCommand
     *
     * @param  class-string<TQuery>  $queryCommandClass
     * @param  array<string, mixed>  $input
     * @return TQuery|null
     */
    protected function listCommandOrRefusal(string $queryCommandClass, array $input): ?QueryCommand
    {
        try {
            return $queryCommandClass::validateAndCreate(array_filter($input, fn (mixed $value): bool => $value !== null));
        } catch (ValidationException $validationException) {
            $this->notifyRefusal($validationException->getMessage());

            return null;
        }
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
        /** @var array<string, mixed> $formState */
        $formState = $schema->getRawState();

        return ValidationException::withMessages(collect($validationException->errors())
            ->mapWithKeys(fn (array $messages, string $key): array => [$statePath.'.'.$this->formKeyOf($key, $formState) => $messages])
            ->all());
    }

    /**
     * A command names a list item by its position; the form keys its items by their own keys.
     *
     * @param  array<string, mixed>  $formState
     */
    protected function formKeyOf(string $commandKey, array $formState): string
    {
        if (preg_match('/(\w+)\.(\d+)\.(.+)/', $commandKey, $parts) !== 1) {
            return $commandKey;
        }

        /** @var array<array-key, mixed> $items */
        $items = $formState[$parts[1]];
        /** @var array<array-key, array-key> $itemKeys */
        $itemKeys = array_keys($items);

        return $parts[1].'.'.$itemKeys[$parts[2]].'.'.$parts[3];
    }
}
