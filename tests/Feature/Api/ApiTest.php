<?php

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Address;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingArea;
use App\Models\User;
use App\Services\Checkout\CheckoutData;
use App\Services\Checkout\PlaceOrder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\GovernorateSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TaxRateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Tests\TestCase;

/** The mobile app API (/api/v1): catalog, sign-in, guest cart, checkout and the customer's own records. */
class ApiTest extends TestCase
{
    use RefreshDatabase;

    private string $guest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RolesAndPermissionsSeeder::class, GovernorateSeeder::class, TaxRateSeeder::class, DemoCatalogSeeder::class]);
        $this->guest = (string) Str::uuid();
        RateLimiter::clear('api-auth');
    }

    private function inStockVariant(): ProductVariant
    {
        return ProductVariant::query()->where('is_active', true)->where('stock_quantity', '>', 3)
            ->whereHas('product', fn ($q) => $q->published())->firstOrFail();
    }

    private function token(User $user): string
    {
        return $user->createToken('test', ['shop'])->plainTextToken;
    }

    private function address(): array
    {
        return [
            'first_name' => 'Sara', 'last_name' => 'Kamal', 'phone' => '٠١٠٠١٢٣٤٥٦٧',
            'shipping_area_id' => ShippingArea::query()->where('is_active', true)->value('id'),
            'street' => '12 Fawzy Moaz St', 'building' => '7',
        ];
    }

    private function placeOrderFor(User $user): Order
    {
        $cart = new Cart;
        $cart->forceFill(['user_id' => $user->id])->save();
        $cart->items()->create(['product_variant_id' => $this->inStockVariant()->id, 'quantity' => 1]);

        return app(PlaceOrder::class)->handle($user, new CheckoutData(
            idempotencyKey: (string) Str::uuid(),
            paymentMethod: PaymentMethod::CashOnDelivery,
            address: ['phone' => '01001234567'] + $this->address(),
        ));
    }

    public function test_catalog_answers_in_the_requested_language(): void
    {
        $this->getJson('/api/v1/home', ['Accept-Language' => 'ar'])
            ->assertOk()
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('data.hero.0.title', 'صُنعت لترافقك')
            ->assertJsonCount(3, 'data.bestSellers.tabs');

        $this->getJson('/api/v1/menu')->assertOk()
            ->assertJsonPath('data.nav.0.name', 'Women')
            ->assertJsonPath('data.about.columns.0.links.0.name', 'Our story');

        $women = $this->getJson('/api/v1/categories/women?sort=price_asc&in_stock=1')->assertOk();
        $prices = collect($women->json('data.products'))->pluck('price');
        $this->assertNotEmpty($prices);
        $this->assertSame($prices->sort()->values()->all(), $prices->all());
        $this->assertNotNull($women->json('data.products.0.slug'));

        $slug = $women->json('data.products.0.slug');
        $this->getJson("/api/v1/products/{$slug}")->assertOk()
            ->assertJsonStructure(['data' => ['id', 'name', 'images', 'attributes', 'variants' => [['id', 'price', 'in_stock', 'values']], 'default_variant_id', 'related']]);

        $this->getJson('/api/v1/products/no-such-product')->assertNotFound();
        $this->getJson('/api/v1/categories/all?q=dress')->assertOk();
        $this->getJson('/api/v1/governorates')->assertOk()->assertJsonStructure(['data' => [['id', 'name', 'areas' => [['id', 'name', 'price']]]]]);
        $this->getJson('/api/v1/pages/our-story')->assertOk()->assertJsonPath('data.title', 'Our story');
    }

    public function test_answers_are_never_cached(): void
    {
        $this->assertStringContainsString('no-store', $this->getJson('/api/v1/menu')->headers->get('Cache-Control'));
    }

    public function test_a_guest_cart_needs_the_guest_token_and_follows_the_same_rules(): void
    {
        $variant = $this->inStockVariant();

        $this->postJson('/api/v1/cart/items', ['variant_id' => $variant->id])->assertStatus(422)->assertJsonValidationErrors('X-Guest-Token');

        $headers = ['X-Guest-Token' => $this->guest];
        $this->postJson('/api/v1/cart/items', ['variant_id' => $variant->id, 'quantity' => 2], $headers)
            ->assertCreated()
            ->assertJsonPath('data.count', 2)
            ->assertJsonPath('data.lines.0.variant_id', $variant->id);

        $this->postJson('/api/v1/cart/items', ['variant_id' => $variant->id, 'quantity' => 11], $headers)->assertStatus(422);

        // Another guest token sees an empty cart.
        $this->getJson('/api/v1/cart', ['X-Guest-Token' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.count', 0);

        $line = $this->getJson('/api/v1/cart', $headers)->json('data.lines.0.id');
        $this->patchJson("/api/v1/cart/items/{$line}", ['quantity' => 1], $headers)->assertOk()->assertJsonPath('data.count', 1);
        $this->deleteJson("/api/v1/cart/items/{$line}", [], $headers)->assertOk()->assertJsonPath('data.count', 0);
    }

    public function test_sign_in_returns_a_token_and_merges_the_guest_basket(): void
    {
        $user = User::factory()->create();
        $variant = $this->inStockVariant();
        $headers = ['X-Guest-Token' => $this->guest];

        $this->postJson('/api/v1/cart/items', ['variant_id' => $variant->id], $headers)->assertCreated();
        $this->postJson("/api/v1/wishlist/{$variant->product_id}", [], $headers)->assertOk()->assertJsonPath('data.saved', true);

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong', 'device_name' => 'Pixel'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $token = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel'], $headers)
            ->assertOk()
            ->assertJsonPath('data.user.email', $user->email)
            ->json('data.token');

        $this->assertStringContainsString('|ishop_', $token); // id|prefix+secret: GitHub secret scanning can spot leaks

        $auth = ['Authorization' => "Bearer {$token}"];
        $this->getJson('/api/v1/me', $auth)->assertOk()->assertJsonPath('data.id', $user->id);
        $this->getJson('/api/v1/cart', $auth)->assertJsonPath('data.count', 1);
        $this->getJson('/api/v1/wishlist', $auth)->assertJsonPath('data.ids', [$variant->product_id]);

        $this->postJson('/api/v1/auth/logout', [], $auth)->assertOk();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_sign_in_is_rate_limited(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong', 'device_name' => 'Pixel'])->assertStatus(422);
        }

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel'])->assertStatus(429);
    }

    public function test_two_factor_accounts_need_a_code(): void
    {
        $user = User::factory()->withTwoFactor()->create(['two_factor_secret' => encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey())]);
        $login = ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel'];

        $this->postJson('/api/v1/auth/login', $login)->assertStatus(422)->assertJsonPath('two_factor', true);
        $this->postJson('/api/v1/auth/login', $login + ['code' => '000000'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/auth/login', $login + ['recovery_code' => 'recovery-code-1'])->assertOk()->assertJsonStructure(['data' => ['token']]);

        // A recovery code works once.
        $this->postJson('/api/v1/auth/login', $login + ['recovery_code' => 'recovery-code-1'])->assertStatus(422);
    }

    public function test_blocked_accounts_cannot_sign_in_and_lose_their_tokens(): void
    {
        $user = User::factory()->create();
        $token = $this->token($user);
        $user->forceFill(['is_active' => false])->save();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $this->getJson('/api/v1/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_register_creates_the_account_and_a_token(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Sara Kamal', 'email' => 'sara@example.com',
            'password' => 'A-strong-pass-2026', 'password_confirmation' => 'A-strong-pass-2026', 'device_name' => 'Pixel',
        ])->assertCreated()->assertJsonPath('data.user.email', 'sara@example.com')->assertJsonStructure(['data' => ['token']]);

        $this->postJson('/api/v1/auth/register', ['name' => 'X', 'email' => 'sara@example.com', 'password' => 'short', 'device_name' => 'Pixel'])
            ->assertStatus(422)->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_account_routes_need_a_token(): void
    {
        foreach (['/api/v1/me', '/api/v1/orders', '/api/v1/addresses', '/api/v1/checkout'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer ishop_not-a-real-token'])->assertUnauthorized();
    }

    public function test_cash_on_delivery_checkout_places_one_order_per_key(): void
    {
        $user = User::factory()->create();
        $auth = ['Authorization' => 'Bearer '.$this->token($user)];
        $variant = $this->inStockVariant();
        Coupon::create(['code' => 'WELCOME10', 'type' => 'percentage', 'value' => 10]);

        $this->postJson('/api/v1/cart/items', ['variant_id' => $variant->id, 'quantity' => 2], $auth)->assertCreated();
        $this->postJson('/api/v1/checkout/coupon', ['code' => 'nope'], $auth)->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/checkout/coupon', ['code' => 'welcome10'], $auth)->assertOk()->assertJsonPath('data.code', 'WELCOME10');

        $areaId = $this->address()['shipping_area_id'];
        $checkout = $this->getJson("/api/v1/checkout?area={$areaId}", $auth)->assertOk()
            ->assertJsonPath('data.payment_methods', ['cod'])
            ->assertJsonPath('data.coupon', 'WELCOME10')
            ->assertJsonPath('data.quote.has_area', true);

        $body = [
            'idempotency_key' => $checkout->json('data.idempotency_key'),
            'payment_method' => 'cod',
            'address' => $this->address(),
            'save_address' => true,
            'expected_total' => $checkout->json('data.quote.grand_total'),
        ];

        $this->postJson('/api/v1/checkout', ['payment_method' => 'stripe'] + $body, $auth)->assertStatus(422)->assertJsonValidationErrors('payment_method');
        $this->postJson('/api/v1/checkout', ['expected_total' => 1] + $body, $auth)->assertStatus(422);

        $number = $this->postJson('/api/v1/checkout', $body, $auth)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.number');
        $this->postJson('/api/v1/checkout', $body, $auth)->assertCreated()->assertJsonPath('data.number', $number);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame('01001234567', Address::query()->sole()->phone);
        $this->getJson('/api/v1/cart', $auth)->assertJsonPath('data.count', 0);

        $this->getJson('/api/v1/orders', $auth)->assertOk()->assertJsonPath('data.0.number', $number);
        $this->postJson("/api/v1/orders/{$number}/cancel", [], $auth)->assertOk()->assertJsonPath('data.status', OrderStatus::Cancelled->value);
        $this->postJson("/api/v1/orders/{$number}/cancel", [], $auth)->assertStatus(409);
    }

    public function test_customers_only_reach_their_own_orders_and_addresses(): void
    {
        $owner = User::factory()->create();
        $other = ['Authorization' => 'Bearer '.$this->token(User::factory()->create())];
        $address = $owner->addresses()->create($this->address() + [
            'phone' => '01001234567',
            'governorate_id' => ShippingArea::query()->whereKey($this->address()['shipping_area_id'])->value('governorate_id'),
        ]);

        $this->putJson("/api/v1/addresses/{$address->id}", $this->address(), $other)->assertNotFound();
        $this->deleteJson("/api/v1/addresses/{$address->id}", [], $other)->assertNotFound();
        $this->getJson('/api/v1/addresses', $other)->assertOk()->assertJsonCount(0, 'data.addresses');

        $order = $this->placeOrderFor($owner);
        $this->getJson("/api/v1/orders/{$order->number}", $other)->assertNotFound();
    }

    public function test_addresses_can_be_added_changed_and_removed(): void
    {
        $auth = ['Authorization' => 'Bearer '.$this->token(User::factory()->create())];

        $this->postJson('/api/v1/addresses', ['phone' => '123'] + $this->address(), $auth)->assertStatus(422)->assertJsonValidationErrors('phone');
        $id = $this->postJson('/api/v1/addresses', $this->address(), $auth)->assertCreated()->assertJsonPath('data.0.is_default', true)->json('data.0.id');
        $this->putJson("/api/v1/addresses/{$id}", ['street' => 'New St'] + $this->address(), $auth)->assertOk()->assertJsonPath('data.0.fields.street', 'New St');
        $this->deleteJson("/api/v1/addresses/{$id}", [], $auth)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_unpublished_products_cannot_be_saved_or_shown(): void
    {
        $product = Product::query()->firstOrFail();
        $product->forceFill(['status' => 'draft'])->save();

        $this->getJson("/api/v1/products/{$product->slug}")->assertNotFound();
        $this->postJson("/api/v1/wishlist/{$product->id}", [], ['X-Guest-Token' => $this->guest])->assertStatus(422);
    }
}
