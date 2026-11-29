<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shop\AddressRequest;
use App\Services\Account\AddressBook;
use App\Support\Storefront\ShippingOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** My account → Addresses. Every action is scoped to the signed-in customer's own addresses (AddressBook). */
class AddressController extends Controller
{
    public function __construct(private readonly AddressBook $book) {}

    public function index(Request $request, ShippingOptions $shipping): Response
    {
        return Inertia::render('shop/account/addresses', [
            'addresses' => $this->book->list($request->user()),
            'governorates' => $shipping->governorates(),
        ]);
    }

    public function store(AddressRequest $request): RedirectResponse
    {
        $saved = $this->book->add($request->user(), $request->validated());

        Inertia::flash('toast', $saved
            ? ['type' => 'success', 'message' => __('shop.address.saved')]
            : ['type' => 'error', 'message' => __('shop.address.too_many')]);

        return back();
    }

    public function update(AddressRequest $request, int $address): RedirectResponse
    {
        $this->book->update($request->user(), $address, $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('shop.address.saved')]);

        return back();
    }

    public function destroy(Request $request, int $address): RedirectResponse
    {
        $this->book->remove($request->user(), $address);

        return back();
    }

    public function makeDefault(Request $request, int $address): RedirectResponse
    {
        $this->book->makeDefault($request->user(), $address);

        return back();
    }
}
