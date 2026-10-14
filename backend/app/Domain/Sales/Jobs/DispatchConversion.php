<?php

namespace App\Domain\Sales\Jobs;

use App\Domain\Sales\ConversionPlatforms;
use App\Domain\Sales\Conversions\Conversion;
use App\Domain\Sales\Conversions\ConversionRejected;
use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\Models\CheckoutIntent;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Envia uma conversão pendente a uma plataforma. A linha é bloqueada e só
 * sai de "pending" uma vez: execuções repetidas do job não reenviam.
 */
final class DispatchConversion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public readonly string $dispatchId) {}

    public function handle(ConversionPlatforms $platforms): void
    {
        DB::transaction(function () use ($platforms): void {
            $row = DB::selectOne(
                'select d.id, d.platform, d.status, e.id as event_id, e.event_name, e.intent_id, e.value, e.currency, e.occurred_at
                   from sales.conversion_dispatches d join sales.funnel_events e on e.id = d.funnel_event_id
                  where d.id = ? for update of d',
                [$this->dispatchId],
            );

            if ($row === null || $row->status !== 'pending') {
                return;
            }

            $adapter = $platforms->adapter($row->platform);

            if (! $adapter->isEnabled()) {
                $this->mark('disabled', null);

                return;
            }

            $intent = $row->intent_id === null ? null : CheckoutIntent::query()->with(['lead', 'user'])->find($row->intent_id);

            try {
                $adapter->send(new Conversion(
                    eventId: $row->event_id,
                    event: FunnelEvent::from($row->event_name),
                    occurredAt: CarbonImmutable::parse($row->occurred_at),
                    value: $row->value,
                    currency: $row->currency,
                    email: $intent?->contactEmail(),
                    fbclid: $intent?->utm('fbclid'),
                    gclid: $intent?->utm('gclid'),
                    gbraid: $intent?->utm('gbraid'),
                    wbraid: $intent?->utm('wbraid'),
                    sourceUrl: $this->sourceUrl($intent),
                ));
                $this->mark('sent', null);
            } catch (ConversionRejected $rejected) {
                $this->mark('failed', $rejected->getMessage());
            }
        });
    }

    private function mark(string $status, ?string $error): void
    {
        DB::update(
            'update sales.conversion_dispatches set status = ?, attempts = attempts + 1, last_error = ?, sent_at = case when ? = \'sent\' then now() else sent_at end, updated_at = now() where id = ?',
            [$status, $error === null ? null : Str::limit($error, 250), $status, $this->dispatchId],
        );
    }

    private function sourceUrl(?CheckoutIntent $intent): ?string
    {
        $path = $intent?->utm('landing_path');

        return $path === null ? null : rtrim((string) config('n1rota.marketing.site_url'), '/').$path;
    }
}
