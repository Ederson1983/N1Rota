<?php

namespace App\Domain\Sales;

use App\Domain\Sales\Conversions\ConversionAdapter;
use App\Domain\Sales\Conversions\GoogleAdsConversions;
use App\Domain\Sales\Conversions\MetaConversionsApi;
use App\Domain\Sales\Enums\FunnelEvent;

/** Plataformas de anúncio que recebem cada evento do funil pelo servidor. */
final class ConversionPlatforms
{
    public function __construct(
        private readonly MetaConversionsApi $meta,
        private readonly GoogleAdsConversions $google,
    ) {}

    /** @return array<string, ConversionAdapter> */
    public function for(FunnelEvent $event): array
    {
        return array_filter([
            'meta' => $event->metaName() === null ? null : $this->meta,
            'google' => $event->googleConversion() === null ? null : $this->google,
        ]);
    }

    public function adapter(string $platform): ConversionAdapter
    {
        return match ($platform) {
            'meta' => $this->meta,
            'google' => $this->google,
        };
    }
}
