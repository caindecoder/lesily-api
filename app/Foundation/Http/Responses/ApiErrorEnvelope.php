<?php

namespace App\Foundation\Http\Responses;

use Closure;
use Throwable;
use Illuminate\Http\Request;
use Illuminate\Support\Traits\ReflectsClosures;
use Illuminate\Foundation\Configuration\Exceptions;

class ApiErrorEnvelope
{
    use ReflectsClosures;

    public function __construct(protected Exceptions $exceptions) {}

    public function render(Closure $closure): void
    {
        $throwableClass = $this->firstClosureParameterType($closure);

        $this->exceptions->render(function (Throwable $throwable, Request $request) use ($closure, $throwableClass): mixed {
            if (! $throwable instanceof $throwableClass || $this->isPanelRequest($request)) {
                return null;
            }

            return $closure($throwable);
        });
    }

    protected function isPanelRequest(Request $request): bool
    {
        return $request->getHost() === config('platform.panel_domain') && ! $request->is('api/*');
    }
}
