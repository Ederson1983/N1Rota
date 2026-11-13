<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Support\CentralSupportUpdates;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/v1/integrations/central/support-updates — retorno do atendimento da Nissitech Central. */
final class CentralSupportUpdateController extends Controller
{
    public function __invoke(Request $request, CentralSupportUpdates $updates): JsonResponse
    {
        $headers = array_map(fn ($v) => (string) ($v[0] ?? ''), array_change_key_case($request->headers->all(), CASE_LOWER));

        return response()->json($updates->receive((string) $request->getContent(), $headers));
    }
}
