<?php

namespace App\Support\Storefront;

use App\Models\Governorate;
use App\Models\ShippingArea;

/** Where we deliver right now: active governorates with at least one active area. Shared by the site and the API. */
class ShippingOptions
{
    /** @return list<array{id: int, name: string, areas: list<array{id: int, name: string, price: int}>}> */
    public function governorates(): array
    {
        return Governorate::query()->active()
            ->with(['shippingAreas' => fn ($q) => $q->active()])
            ->get()
            ->filter(fn (Governorate $g): bool => $g->shippingAreas->isNotEmpty())
            ->map(fn (Governorate $g): array => [
                'id' => $g->getKey(),
                'name' => $g->name,
                'areas' => $g->shippingAreas->map(fn (ShippingArea $a): array => ['id' => $a->getKey(), 'name' => $a->name, 'price' => (int) $a->shipping_price])->values()->all(),
            ])
            ->values()
            ->all();
    }
}
