<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentMethod;
use App\Exceptions\CheckoutException;
use App\Exceptions\CouponException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ApiCheckoutRequest;
use App\Models\Order;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\Checkout\CheckoutData;
use App\Services\Checkout\PlaceOrder;
use App\Support\Storefront\CartDrawer;
use App\Support\Storefront\CheckoutSummary;
use App\Support\Storefront\OrderPresenter;
use App\Support\Storefront\ShippingOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Checkout in the app: cash on delivery (card payments come later, with
 * Stripe's mobile SDK). Prices here are a preview; PlaceOrder recomputes
 * everything under row locks, refuses if the total the customer saw has
 * changed, and the idempotency key makes a retried request one order.
 */
class CheckoutController extends Controller
{
    public function __construct(
        private readonly CartService $carts,
        private readonly CheckoutSummary $summary,
    ) {}

    /** ?area= previews shipping for an area before an address is saved. */
    public function show(Request $request, ShippingOptions $shipping, CartDrawer $drawer): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $cart = $this->carts->current();

        if (! $cart || ! $cart->items()->exists()) {
            throw ValidationException::withMessages(['cart' => __('shop.checkout.cart_empty')]);
        }

        $addresses = $this->summary->deliverableAddresses($user);
        $area = $this->summary->area($request->integer('area') ?: $addresses->first()?->shipping_area_id);
        $cartData = $drawer->data();

        return response()->json(['data' => [
            'idempotency_key' => (string) Str::uuid(),
            'email' => $user->email,
            'lines' => $cartData['lines'],
            'has_issues' => $cartData['has_issues'],
            'quote' => $this->summary->quote($cart, $area, $user),
            'coupon' => $cart->coupon_id ? $cart->coupon()->value('code') : null,
            'addresses' => $this->summary->addressList($addresses),
            'governorates' => $shipping->governorates(),
            'area_id' => $area?->getKey(),
            'payment_methods' => [PaymentMethod::CashOnDelivery->value],
        ]]);
    }

    public function applyCoupon(Request $request): JsonResponse
    {
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:50']])['code'];
        $cart = $this->carts->current() ?? throw ValidationException::withMessages(['code' => __('checkout.errors.empty_cart')]);

        try {
            $coupon = $this->summary->applyCoupon($cart, $code, $request->user());
        } catch (CouponException $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }

        return response()->json(['data' => ['code' => $coupon->code]]);
    }

    public function removeCoupon(): JsonResponse
    {
        $this->carts->current()?->forceFill(['coupon_id' => null])->save();

        return response()->json(['data' => ['code' => null]]);
    }

    public function store(ApiCheckoutRequest $request, PlaceOrder $placeOrder, OrderPresenter $presenter): JsonResponse
    {
        $data = $request->validated();

        try {
            $order = $placeOrder->handle($request->user(), new CheckoutData(
                idempotencyKey: $data['idempotency_key'],
                paymentMethod: PaymentMethod::CashOnDelivery,
                addressId: $data['address_id'] ?? null,
                address: $data['address'] ?? null,
                saveAddress: (bool) ($data['save_address'] ?? false),
                customerNote: $data['customer_note'] ?? null,
                expectedTotal: (int) $data['expected_total'],
            ));
        } catch (CheckoutException|CouponException $e) {
            // The app reloads the checkout to show fresh lines and totals.
            return response()->json(['message' => $e->getMessage()], 422);
        }

        /** @var Order $order */
        $order->load(['items', 'address', 'statusHistory']);

        return response()->json([
            'message' => __('shop.checkout.placed', ['number' => $order->number]),
            'data' => $presenter->detail($order),
        ], 201);
    }
}
