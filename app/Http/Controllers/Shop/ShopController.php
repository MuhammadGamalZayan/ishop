<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Cart\WishlistService;
use App\Support\Storefront\Catalog;
use App\Support\Storefront\CategoryListing;
use App\Support\Storefront\HomePage;
use App\Support\Storefront\ProductPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ShopController extends Controller
{
    public function __construct(private readonly Catalog $catalog) {}

    /** Home page: every section comes from the admin panel (Home page), see HomePage. */
    public function home(HomePage $home): Response
    {
        return Inertia::render('shop/home', $home->data());
    }

    /** Filters, sort and facets live in CategoryListing (the API uses the same). */
    public function category(Request $request, CategoryListing $listing, string $slug): Response
    {
        return Inertia::render('shop/category', $listing->data($request, $slug));
    }

    /** Saved products (guests too, by the cookie token). Products no longer sold drop out. */
    public function wishlist(): Response
    {
        $ids = app(WishlistService::class)->productIds();

        return Inertia::render('shop/wishlist', [
            'products' => $this->catalog->cards($this->catalog->cardQuery()->whereKey($ids)->get()),
        ]);
    }

    public function product(string $slug): Response
    {
        return Inertia::render('shop/product', [
            'product' => app(ProductPage::class)->data(self::liveProduct($slug)),
        ]);
    }

    /** What the quick-add window needs: options, variants, images, price (JSON, no page). */
    public function quick(string $slug): JsonResponse
    {
        return response()->json(app(ProductPage::class)->quick(self::liveProduct($slug)));
    }

    /** A published product with at least one active variant, else 404. */
    public static function liveProduct(string $slug): Product
    {
        $product = Product::query()
            ->published()
            ->where('slug', $slug)
            ->with([
                'media',
                'brand',
                'categories' => fn ($q) => $q->active(),
                'variants' => fn ($q) => $q->where('is_active', true)->with('attributeValues.productAttribute'),
            ])
            ->firstOrFail();

        abort_if($product->variants->isEmpty(), 404);

        return $product;
    }
}
