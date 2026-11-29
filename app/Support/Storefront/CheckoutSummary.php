<?php

namespace App\Support\Storefront;

use App\Exceptions\CouponException;
use App\Models\Address;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\ShippingArea;
use App\Models\User;
use App\Services\Cart\CartIssue;
use App\Services\Cart\CartReview;
use App\Services\Checkout\CouponRules;
use App\Services\Checkout\Pricing;
use Illuminate\Support\Collection;

/**
 * What the checkout shows before the order is placed: saved addresses we
 * deliver to, the chosen area and a preview quote. Shared by the site and
 * the API. PlaceOrder recomputes everything under row locks.
 */
class CheckoutSummary
{
    public function __construct(
        private readonly CartReview $review,
        private readonly Pricing $pricing,
        private readonly CouponRules $coupons,
    ) {}

    /** @return Collection<int, Address> saved addresses whose area we still deliver to, default first */
    public function deliverableAddresses(User $user): Collection
    {
        return $user->addresses()->with(['governorate', 'shippingArea'])->latest('is_default')->latest('id')->get()
            ->filter(fn (Address $a): bool => (bool) ($a->shippingArea?->is_active && $a->governorate?->is_active))
            ->values();
    }

    /** @param  Collection<int, Address>  $addresses */
    public function addressList(Collection $addresses): array
    {
        return $addresses->map(fn (Address $a): array => [
            'id' => $a->getKey(),
            'label' => $a->label,
            'is_default' => $a->is_default,
            'shipping_area_id' => $a->shipping_area_id,
            'text' => self::addressText($a),
        ])->values()->all();
    }

    /** The area asked for, else the first saved address's, if we deliver there. */
    public function area(?int $areaId): ?ShippingArea
    {
        return $areaId
            ? ShippingArea::query()->with('governorate')->whereKey($areaId)->where('is_active', true)->first()
            : null;
    }

    /** Preview totals from the lines that can be bought (lines with issues are left out). */
    public function quote(Cart $cart, ?ShippingArea $area, User $user): array
    {
        $items = $this->review->lines($cart)
            ->filter(fn (array $l): bool => $l['issue'] === null || $l['issue'] === CartIssue::OnlyLeft)
            ->map(fn (array $l): array => ['variant' => $l['variant'], 'quantity' => $l['item']->quantity])
            ->values()
            ->all();

        $coupon = $cart->coupon_id ? Coupon::query()->find($cart->coupon_id) : null;
        $quote = $this->pricing->quote($items, $coupon, $area, $user);

        return [
            ...$quote->toArray(),
            'item_count' => $quote->itemCount(),
            'has_area' => $area !== null,
        ];
    }

    /** @throws CouponException */
    public function applyCoupon(Cart $cart, string $code, User $user): Coupon
    {
        $coupon = $this->coupons->find($code);
        $this->coupons->assertUsable($coupon, $this->subtotal($cart), $user);

        $cart->forceFill(['coupon_id' => $coupon->getKey()])->save();

        return $coupon;
    }

    private function subtotal(Cart $cart): int
    {
        return (int) $this->review->lines($cart)
            ->filter(fn (array $l): bool => $l['issue'] === null)
            ->sum(fn (array $l): int => $l['variant']->price * $l['item']->quantity);
    }

    public static function addressText(Address $a): string
    {
        return collect([
            trim($a->first_name.' '.$a->last_name),
            trim($a->street.', '.__('shop.address.building_short', ['value' => $a->building])
                .($a->floor ? ', '.__('shop.address.floor_short', ['value' => $a->floor]) : '')
                .($a->apartment ? ', '.__('shop.address.apartment_short', ['value' => $a->apartment]) : '')),
            $a->shippingArea?->name.', '.$a->governorate?->name,
            $a->phone,
        ])->filter()->implode(' · ');
    }
}
