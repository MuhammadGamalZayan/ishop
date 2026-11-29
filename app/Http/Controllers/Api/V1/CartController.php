<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shop\AddToCartRequest;
use App\Http\Requests\Shop\UpdateCartItemRequest;
use App\Services\Cart\CartService;
use App\Services\Cart\WishlistService;
use App\Support\Storefront\CartDrawer;
use App\Support\Storefront\Catalog;
use Illuminate\Http\JsonResponse;

/**
 * Cart and wishlist for the app: the signed-in customer's (Bearer token) or
 * the guest's (X-Guest-Token). Same rules as the website (CartService):
 * stock, 10 per line, 50 lines. Every change answers with the whole cart.
 */
class CartController extends Controller
{
    public function __construct(
        private readonly CartService $cart,
        private readonly CartDrawer $drawer,
    ) {}

    public function show(): JsonResponse
    {
        return $this->cart();
    }

    public function store(AddToCartRequest $request): JsonResponse
    {
        $this->cart->add((int) $request->validated('variant_id'), (int) ($request->validated('quantity') ?? 1));

        return $this->cart(201);
    }

    public function update(UpdateCartItemRequest $request, int $item): JsonResponse
    {
        $this->cart->setQuantity($item, (int) $request->validated('quantity'));

        return $this->cart();
    }

    public function destroy(int $item): JsonResponse
    {
        $this->cart->remove($item);

        return $this->cart();
    }

    public function wishlist(WishlistService $wishlist, Catalog $catalog): JsonResponse
    {
        $ids = $wishlist->productIds();

        return response()->json(['data' => [
            'ids' => $ids,
            'products' => $catalog->cards($catalog->cardQuery()->whereKey($ids)->get()),
        ]]);
    }

    public function toggleWishlist(WishlistService $wishlist, int $product): JsonResponse
    {
        $saved = $wishlist->toggle($product);

        return response()->json(['data' => ['saved' => $saved, 'ids' => $wishlist->productIds()]]);
    }

    private function cart(int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->drawer->data()], $status);
    }
}
