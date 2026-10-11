<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        // Status explícito: o JsonResource responderia 201 para um model
        // criado na mesma requisição/processo.
        return UserResource::make($request->user())
            ->response()
            ->setStatusCode(Response::HTTP_OK);
    }
}
