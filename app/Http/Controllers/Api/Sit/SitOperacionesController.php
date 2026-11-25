<?php

namespace App\Http\Controllers\Api\Sit;

use App\Services\Sit\OperacionSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SitOperacionesController extends SitController
{
    public function store(Request $request): JsonResponse
    {
        return $this->procesar('operaciones', $request, app(OperacionSyncService::class));
    }
}
