<?php

namespace App\Foundation\Auth\IO\Filament\Concerns;

use Illuminate\Validation\ValidationException;
use App\Foundation\UseCases\Commands\QueryCommand;

trait ListsRecordsThroughAUseCase
{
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
}
