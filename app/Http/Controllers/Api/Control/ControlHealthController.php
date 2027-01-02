<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Control;

use App\Services\Control\ControlApiPresenter;
use Illuminate\Http\JsonResponse;

final readonly class ControlHealthController
{
    public function __construct(
        private ControlApiPresenter $presenter,
    ) {}

    public function show(): JsonResponse
    {
        return $this->presenter->success($this->presenter->health());
    }
}
