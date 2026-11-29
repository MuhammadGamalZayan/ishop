<?php

namespace App\Http\Controllers\Shop;

use App\Enums\OrderStatus;
use App\Exceptions\InvalidOrderTransitionException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderWorkflow;
use App\Support\Storefront\OrderPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** My account → My orders and the order page with tracking. Customers see only their own orders. */
class AccountController extends Controller
{
    public function __construct(private readonly OrderPresenter $presenter) {}

    public function orders(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $page = $user->orders()
            ->with(['items' => fn ($q) => $q->with('variant.product.media')])
            ->latest('placed_at')
            ->paginate(10);

        return Inertia::render('shop/account/orders', [
            'orders' => collect($page->items())->map(fn (Order $o): array => [
                ...$this->presenter->summary($o),
                'url' => route('shop.account.order', ['number' => $o->number]),
            ]),
            'pagination' => ['prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
        ]);
    }

    public function order(Request $request, string $number): Response
    {
        $order = self::own($request, $number);
        $order->load(['items', 'address', 'statusHistory']);

        return Inertia::render('shop/account/order', [
            'order' => $this->presenter->detail($order),
        ]);
    }

    /** A customer may cancel their own order only while it waits for confirmation. */
    public function cancel(Request $request, string $number, OrderWorkflow $workflow): RedirectResponse
    {
        $cancelled = self::cancelOwn($request, $number, $workflow);

        Inertia::flash('toast', $cancelled
            ? ['type' => 'success', 'message' => __('shop.account.cancelled')]
            : ['type' => 'error', 'message' => __('shop.account.cannot_cancel')]);

        return back();
    }

    /** Cancels the customer's pending order; false when it is past that (also when staff confirmed it a moment ago). */
    public static function cancelOwn(Request $request, string $number, OrderWorkflow $workflow): bool
    {
        $order = self::own($request, $number);

        if ($order->status !== OrderStatus::Pending) {
            return false;
        }

        try {
            $workflow->transition($order, OrderStatus::Cancelled, $request->user(), __('shop.account.cancelled_by_customer'));
        } catch (InvalidOrderTransitionException) {
            return false;
        }

        return true;
    }

    /** The order, only if it is this customer's (404 otherwise: never reveal other numbers exist). */
    public static function own(Request $request, string $number): Order
    {
        return Order::query()->where('number', $number)->where('user_id', $request->user()->getKey())->firstOrFail();
    }
}
