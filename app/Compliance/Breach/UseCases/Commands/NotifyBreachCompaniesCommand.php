<?php

namespace App\Compliance\Breach\UseCases\Commands;

use Spatie\LaravelData\Data;
use App\Foundation\UseCases\Attributes\OpaqueString;

class NotifyBreachCompaniesCommand extends Data
{
    #[OpaqueString('the incident is read once, locked, inside the transaction')]
    public string $breachId;

    /**
     * The one key is the incident id the page holds: server-sourced, no rule (amendment AQ);
     * the interactor's locked find refuses an unknown id. The method stays because the AQ
     * guard requires one on every command a request boundary references.
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [];
    }
}
