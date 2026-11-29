<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Shop\AccountController as WebAccount;
use App\Http\Requests\Shop\AddressRequest;
use App\Models\Order;
use App\Models\User;
use App\Services\Account\AddressBook;
use App\Services\Orders\OrderWorkflow;
use App\Support\Storefront\OrderPresenter;
use App\Support\Storefront\ShippingOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * My orders and My addresses in the app. Same rules as the website: only
 * the customer's own records (another customer's order number or address id
 * is a 404), cancel only while pending, at most AddressBook::MAX addresses.
 */
class AccountController extends Controller
{
    public function __construct(private readonly OrderPresenter $presenter) {}

    public function orders(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $page = $user->orders()
            ->with(['items' => fn ($q) => $q->with('variant.product.media')])
            ->latest('placed_at')
            ->paginate(10);

        return response()->json([
            'data' => collect($page->items())->map(fn (Order $o): array => $this->presenter->summary($o))->values(),
            'meta' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function order(Request $request, string $number): JsonResponse
    {
        $order = WebAccount::own($request, $number);
        $order->load(['items', 'address', 'statusHistory']);

        return response()->json(['data' => $this->presenter->detail($order)]);
    }

    public function cancel(Request $request, string $number, OrderWorkflow $workflow): JsonResponse
    {
        if (! WebAccount::cancelOwn($request, $number, $workflow)) {
            return response()->json(['message' => __('api.cannot_cancel')], 409);
        }

        return $this->order($request, $number)->setStatusCode(200);
    }

    public function addresses(Request $request, AddressBook $book, ShippingOptions $shipping): JsonResponse
    {
        return response()->json(['data' => [
            'addresses' => $book->list($request->user()),
            'governorates' => $shipping->governorates(),
        ]]);
    }

    public function storeAddress(AddressRequest $request, AddressBook $book): JsonResponse
    {
        if (! $book->add($request->user(), $request->validated())) {
            return response()->json(['message' => __('api.address_too_many', ['max' => AddressBook::MAX])], 422);
        }

        return response()->json(['message' => __('api.address_saved'), 'data' => $book->list($request->user())], 201);
    }

    public function updateAddress(AddressRequest $request, AddressBook $book, int $address): JsonResponse
    {
        $book->update($request->user(), $address, $request->validated());

        return response()->json(['message' => __('api.address_saved'), 'data' => $book->list($request->user())]);
    }

    public function destroyAddress(Request $request, AddressBook $book, int $address): JsonResponse
    {
        $book->remove($request->user(), $address);

        return response()->json(['data' => $book->list($request->user())]);
    }

    public function defaultAddress(Request $request, AddressBook $book, int $address): JsonResponse
    {
        $book->makeDefault($request->user(), $address);

        return response()->json(['data' => $book->list($request->user())]);
    }
}
