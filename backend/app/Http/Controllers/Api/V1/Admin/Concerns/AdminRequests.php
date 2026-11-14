<?php

namespace App\Http\Controllers\Api\V1\Admin\Concerns;

use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Admin\Federation\StaffFederation;
use App\Domain\Admin\Models\AdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Permissões e filtros comuns do painel Nissitech. */
trait AdminRequests
{
    /** Fuso usado para interpretar as datas dos filtros (operação no Brasil). */
    private const REPORT_TIMEZONE = 'America/Sao_Paulo';

    private function admin(Request $request): AdminUser
    {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');

        return $admin;
    }

    /** Ação sensível: conferida no servidor, independentemente do que o painel mostra. */
    private function requirePermission(Request $request, AdminPermission $permission): AdminUser
    {
        $admin = $this->admin($request);

        // Sessão aberta pela Central: papel local ∩ concessão (StaffFederation).
        if (! StaffFederation::can($request, $admin, $permission)) {
            throw new AccessDeniedHttpException('Seu papel no painel não permite esta ação.');
        }

        return $admin;
    }

    /**
     * Período (de/até, datas inclusivas no fuso da operação; padrão: últimos
     * 30 dias), universo simulado × real, plano e origem.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, simulated: bool, plan: string|null, origin: string|null, status: string|null}
     */
    private function periodFilters(Request $request, array $statuses = []): array
    {
        $data = $request->validate([
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:de'],
            'simulados' => ['nullable', 'boolean'],
            'plano' => ['nullable', 'string', 'max:40'],
            'origem' => ['nullable', Rule::in(['site', 'app'])],
            'status' => ['nullable', Rule::in($statuses)],
        ]);

        $today = CarbonImmutable::now(self::REPORT_TIMEZONE);
        $to = isset($data['ate']) ? CarbonImmutable::parse($data['ate'], self::REPORT_TIMEZONE) : $today;
        $from = isset($data['de']) ? CarbonImmutable::parse($data['de'], self::REPORT_TIMEZONE) : $to->subDays(29);

        if ($from->diffInDays($to) > 731) {
            $from = $to->subDays(731);
        }

        return [
            'from' => $from->startOfDay()->utc(),
            'to' => $to->addDay()->startOfDay()->utc(),
            'simulated' => (bool) ($data['simulados'] ?? false),
            'plan' => $data['plano'] ?? null,
            'origin' => $data['origem'] ?? null,
            'status' => $data['status'] ?? null,
        ];
    }

    /** @param  array{from: CarbonImmutable, to: CarbonImmutable, simulated: bool}  $filters */
    private function periodPayload(array $filters): array
    {
        return [
            'from' => $filters['from']->setTimezone(self::REPORT_TIMEZONE)->toDateString(),
            'to' => $filters['to']->setTimezone(self::REPORT_TIMEZONE)->subDay()->toDateString(),
            'simulated' => $filters['simulated'],
            'plan' => $filters['plan'] ?? null,
            'origin' => $filters['origin'] ?? null,
        ];
    }
}
