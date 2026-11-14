<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Admin\Federation\StaffFederation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/v1/integrations/central/staff-events — encerramento de acesso federado avisado pela Central. */
final class CentralStaffEventController extends Controller
{
    public function __invoke(Request $request, StaffFederation $federation): JsonResponse
    {
        $headers = array_map(fn ($v) => (string) ($v[0] ?? ''), array_change_key_case($request->headers->all(), CASE_LOWER));

        return response()->json($federation->receive((string) $request->getContent(), $headers));
    }
}
