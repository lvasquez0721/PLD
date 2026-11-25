<?php

namespace App\Http\Controllers\Api\Sit;

use App\Services\Sit\ClienteSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SitClientesController extends SitController
{
    public function store(Request $request): JsonResponse
    {
        return $this->procesar('clientes', $request, app(ClienteSyncService::class));
    }
}
