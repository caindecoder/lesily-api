<?php

namespace App\Foundation\Auth\IO\Filament\Concerns;

use Illuminate\Validation\ValidationException;
use App\Foundation\UseCases\Commands\QueryCommand;
use Filament\Support\Components\Attributes\Unexposed;

trait ListsRecordsThroughAUseCase
{
    protected bool $tableStateRefused = false;

    /**
     * Filters read from the page's address, checked before Filament fills its filter form with them.
     */
    #[Unexposed]
    public function mountListsRecordsThroughAUseCase(): void
    {
        if ($this->filterStateIsReadable($this->tableFilters ?? [])) {
            return;
        }

        $this->tableFilters = null;
        $this->notifyRefusal('The list\'s filters, search or page could not be read.');
        $this->tableStateRefused = true;
    }

    #[Unexposed]
    public function callListsRecordsThroughAUseCase(): void
    {
        $this->refuseTableStateItCannotRead();
    }

    #[Unexposed]
    public function renderingListsRecordsThroughAUseCase(): void
    {
        $this->refuseTableStateItCannotRead();
    }

    protected function refuseTableStateItCannotRead(): void
    {
        if ($this->tableStateIsReadable()) {
            return;
        }

        $this->paginators = [];
        $this->tableSearch = '';
        $this->resetTable();
        $this->notifyRefusal('The list\'s filters, search or page could not be read.');
        $this->tableStateRefused = true;
    }

    /**
     * The list command built from a page's input, its empty values left out — or
     * null after the refusal is shown, when the input or the table's state is refused.
     *
     * @template TQuery of QueryCommand
     *
     * @param  class-string<TQuery>  $queryCommandClass
     * @param  array<string, mixed>  $input
     * @return TQuery|null
     */
    protected function listCommandOrRefusal(string $queryCommandClass, array $input): ?QueryCommand
    {
        if ($this->tableStateRefused) {
            return null;
        }

        try {
            return $queryCommandClass::validateAndCreate(array_filter($input, fn (mixed $value): bool => $value !== null));
        } catch (ValidationException $validationException) {
            $this->notifyRefusal($validationException->getMessage());

            return null;
        }
    }

    protected function tableStateIsReadable(): bool
    {
        return $this->filtersAreReadable() && $this->isOneValue($this->tableSearch) && is_array($this->paginators) && is_int($this->getTablePage());
    }

    protected function filtersAreReadable(): bool
    {
        return $this->filterStateIsReadable($this->tableFilters) && $this->filterStateIsReadable($this->tableDeferredFilters);
    }

    /**
     * The applied filters, or the filter form a browser fills in before they are applied.
     */
    protected function filterStateIsReadable(mixed $filters): bool
    {
        if ($filters === null && ! $this->getTable()->isFilterable()) {
            return true;
        }

        return is_array($filters)
            && collect($filters)->every(fn (mixed $filterState): bool => $filterState === null || $this->isAGroupOfValues($filterState));
    }

    protected function isAGroupOfValues(mixed $filterState): bool
    {
        return is_array($filterState) && collect($filterState)->every(fn (mixed $field): bool => $this->isOneValue($field));
    }

    protected function isOneValue(mixed $value): bool
    {
        return $value === null || is_scalar($value);
    }
}
