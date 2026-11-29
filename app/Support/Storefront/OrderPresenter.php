<?php

namespace App\Support\Storefront;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;

/** A customer's order as plain arrays: the list row and the full page. Shared by the site and the API. */
class OrderPresenter
{
    /** Needs items.variant.product.media loaded. */
    public function summary(Order $o): array
    {
        $count = (int) $o->items->sum('quantity');

        return [
            'number' => $o->number,
            'status' => $o->status->value,
            'status_label' => __("checkout.statuses.{$o->status->value}"),
            'placed_at' => $o->placed_at?->translatedFormat('j M Y'),
            'item_count' => $count,
            'items' => trans_choice('shop.account.items', $count, ['count' => $count]),
            'total' => $o->grand_total,
            'images' => $o->items->take(3)->map(fn (OrderItem $i): ?string => $i->variant?->product?->getFirstMediaUrl('images', 'thumb') ?: null)->values()->all(),
        ];
    }

    /** Needs items, address and statusHistory loaded. */
    public function detail(Order $order): array
    {
        $reached = $order->statusHistory->keyBy(fn (OrderStatusHistory $h): string => $h->to_status->value);
        $steps = [OrderStatus::Pending, OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered];
        $a = $order->address;

        return [
            'number' => $order->number,
            'status' => $order->status->value,
            'status_label' => __("checkout.statuses.{$order->status->value}"),
            'placed_at' => $order->placed_at?->translatedFormat('j M Y, H:i'),
            'can_cancel' => $order->status === OrderStatus::Pending,
            'payment' => __("admin.orders.methods.{$order->payment_method->value}").' · '.__("admin.orders.payment_statuses.{$order->payment_status->value}"),
            'timeline' => in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Returned], true)
                ? []
                : collect($steps)->map(fn (OrderStatus $s): array => [
                    'label' => __("shop.account.steps.{$s->value}"),
                    'done' => $reached->has($s->value),
                    'date' => $reached->get($s->value)?->created_at?->translatedFormat('j M'),
                ])->all(),
            'latest_note' => $order->statusHistory->sortByDesc('id')->first(fn (OrderStatusHistory $h): bool => filled($h->comment) && $h->user_id !== $order->user_id && $h->to_status === $order->status)?->comment,
            'items' => $order->items->map(fn (OrderItem $i): array => [
                'name' => $i->product_name,
                'options' => collect($i->options ?? [])->map(fn ($o) => $o['value'][app()->getLocale()] ?? reset($o['value']))->implode(' / '),
                'quantity' => $i->quantity,
                'total' => $i->line_total,
            ])->values()->all(),
            'subtotal' => $order->subtotal,
            'discount' => $order->discount_total,
            'shipping' => $order->shipping_total,
            'total' => $order->grand_total,
            'tax' => $order->tax_total,
            'coupon' => $order->coupon_code,
            'note' => $order->customer_note,
            'address' => $a ? collect([
                trim($a->first_name.' '.$a->last_name),
                $a->street.', '.__('shop.address.building_short', ['value' => $a->building])
                    .($a->floor ? ', '.__('shop.address.floor_short', ['value' => $a->floor]) : '')
                    .($a->apartment ? ', '.__('shop.address.apartment_short', ['value' => $a->apartment]) : ''),
                $a->landmark,
                $a->area_name.', '.$a->governorate_name,
                $a->phone,
            ])->filter()->values()->all() : [],
        ];
    }
}
