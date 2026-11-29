<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Shop\ShopController;
use App\Models\Page;
use App\Support\Storefront\Catalog;
use App\Support\Storefront\CategoryListing;
use App\Support\Storefront\HomePage;
use App\Support\Storefront\ProductPage;
use App\Support\Storefront\ShippingOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read-only shop data. The same classes build the website's pages, so both always match. */
class CatalogController extends Controller
{
    public function __construct(private readonly Catalog $catalog) {}

    /** Every home section set up in the admin panel (Home page). */
    public function home(HomePage $home): JsonResponse
    {
        return response()->json(['data' => $home->data()]);
    }

    /** Header menu (categories with columns, colours, cards) and the About menu. */
    public function menu(): JsonResponse
    {
        return response()->json(['data' => [
            'nav' => $this->catalog->navigation(),
            'about' => $this->catalog->aboutMenu(),
        ]]);
    }

    /** /categories/all lists everything; ?q= searches. */
    public function category(Request $request, CategoryListing $listing, string $slug): JsonResponse
    {
        return response()->json(['data' => $listing->data($request, $slug)]);
    }

    public function product(ProductPage $page, string $slug): JsonResponse
    {
        return response()->json(['data' => $page->data(ShopController::liveProduct($slug))]);
    }

    public function page(string $slug): JsonResponse
    {
        $page = Page::query()->published()->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => [
            'title' => $page->title,
            'body' => $page->body,
            'template' => $page->template,
        ]]);
    }

    public function governorates(ShippingOptions $shipping): JsonResponse
    {
        return response()->json(['data' => $shipping->governorates()]);
    }
}
