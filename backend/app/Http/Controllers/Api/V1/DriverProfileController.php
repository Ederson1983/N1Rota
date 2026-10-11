<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Models\DriverProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\StoreDriverProfileRequest;
use App\Http\Resources\DriverProfileResource;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Perfis operacionais do tenant. Cada tenant mantém no máximo um perfil por
 * modalidade (carro próprio / alugado), como no Rota Livre.
 */
final class DriverProfileController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', DriverProfile::class);

        return DriverProfileResource::collection(DriverProfile::query()->orderBy('profile_type')->get());
    }

    public function store(StoreDriverProfileRequest $request): JsonResponse
    {
        $this->authorize('create', DriverProfile::class);

        try {
            $profile = DriverProfile::create(['profile_type' => $request->profileType()]);
        } catch (UniqueConstraintViolationException $exception) {
            throw new ConflictHttpException('Perfil já existente para esta modalidade.', $exception);
        }

        return DriverProfileResource::make($profile)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(DriverProfile $profile): DriverProfileResource
    {
        $this->authorize('view', $profile);

        return DriverProfileResource::make($profile);
    }
}
