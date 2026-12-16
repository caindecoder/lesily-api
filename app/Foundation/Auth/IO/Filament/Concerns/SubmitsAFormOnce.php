<?php

namespace App\Foundation\Auth\IO\Filament\Concerns;

use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Cache;

trait SubmitsAFormOnce
{
    #[Locked]
    public string $formToken;

    public function mountSubmitsAFormOnce(): void
    {
        $this->formToken = Str::uuid()->toString();
    }

    protected function claimFormToken(): bool
    {
        return Cache::add($this->formToken, true, now()->addHour());
    }

    protected function releaseFormToken(): void
    {
        Cache::forget($this->formToken);
    }
}
