<?php

namespace App\Http\Controllers\Api\Sit;

use App\Services\Sit\PagoSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SitPagosController extends SitController
{
    public function store(Request $request): JsonResponse
    {
        return $this->procesar('pagos', $request, app(PagoSyncService::class));
    }
}
