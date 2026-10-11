<?php

namespace App\Http\Resources;

use App\Domain\Finance\Models\Earning;
use App\Domain\Finance\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Earning */
final class EarningResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'profile_id' => $this->profile_id,
            'work_date' => $this->work_date->toDateString(),
            'platform' => $this->platform->value,
            'shift' => $this->shift->value,
            'amount' => $this->amount,
            'amount_basis' => $this->amount_basis->value,
            'tips' => $this->tips,
            // Valor + gorjetas: equivalente ao "ganho" do Rota Livre.
            'received_total' => Money::add($this->amount, $this->tips),
            'rides_count' => $this->rides_count,
            'distance_km' => $this->distance_km,
            'worked_minutes' => $this->worked_minutes,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
