<?php

namespace App\Http\Controllers\Api\Sit;

use App\Services\Sit\AlertaSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SitAlertasController extends SitController
{
    public function store(Request $request): JsonResponse
    {
        return $this->procesar('alertas', $request, app(AlertaSyncService::class));
    }
}
