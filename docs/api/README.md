# iShop mobile API — v1

The contract between the store (this repo) and the mobile app
([ishop-app](https://github.com/MuhammadGamalZayan/ishop-app)). The app is
built against it. Each change goes in this order: update this file, then the
API and its tests (`tests/Feature/Api`), then the app.

The website and the API use the same classes (`app/Support/Storefront`,
`app/Services`), so prices, stock rules, coupons, VAT and order rules are
always the same in both.

## Basics

| | |
|---|---|
| Base URL | `https://<shop>/api/v1` (HTTPS only in production) |
| Format | JSON. Send `Accept: application/json`. Successful answers wrap the payload in `data`. |
| Language | `Accept-Language: ar` or `en` (default `en`). Names, messages and dates come back in it. |
| Money | Integer **piastres** (100 = 1 EGP). VAT (14 %) is already included in prices. |
| Signed in | `Authorization: Bearer <token>` |
| Guest | `X-Guest-Token: <uuid v4>`. The app makes it once, keeps it in secure storage and sends it on every request. |
| Caching | Every answer is `Cache-Control: no-store`. |

### Errors

| Status | Meaning | Body |
|---|---|---|
| 401 | No token, a wrong or expired token, or a closed account | `{message}` |
| 404 | Not found, including another customer's order or address | `{message}` |
| 409 | Not possible in this state, e.g. cancelling a confirmed order | `{message}` |
| 422 | Validation, or a cart, stock or checkout refusal | `{message, errors?: {field: [text]}}` |
| 429 | Too many requests. Wait for `Retry-After` seconds. | `{message}` |

`message` is already translated, so show it as is.

### Rate limits

| Routes | Limit |
|---|---|
| Everything | 120 a minute per customer or IP |
| `auth/*` | 5 a minute per email + IP, and 20 a minute per IP |
| Cart and wishlist | 60 a minute |
| Placing an order, coupons and cancelling | 10 a minute |

## Sign-in

Tokens come from Sanctum. Each one starts with `ishop_`, which lets secret
scanners spot a leaked token. A token expires after 60 days
(`SANCTUM_EXPIRATION`, in minutes). Each account keeps at most 10 tokens.
Closing or blocking an account revokes its tokens.

| | | |
|---|---|---|
| `POST /auth/register` | `name, email, password, password_confirmation, device_name` | 201 `{data: {token, user}}`. Sends the verification email. |
| `POST /auth/login` | `email, password, device_name`, plus `code` or `recovery_code` when asked | `{data: {token, user}}` |
| `POST /auth/logout` | 🔒 | Revokes this phone's token only |
| `POST /auth/forgot-password` | `email` | Always the same message, so it never reveals whether an account exists |
| `GET /me` | 🔒 | `{data: user}` |

`user` = `{id, name, email, phone, email_verified}`

**Two-factor accounts.** A login without a code answers 422 with
`two_factor: true`. Send the same request again with `code` (6 digits) or a
`recovery_code`. Each recovery code works once.

**Guest basket.** Send `X-Guest-Token` with `login` and `register`. The
guest's cart and wishlist then move into the account.

## Catalog (public)

| | |
|---|---|
| `GET /home` | Every home section from the admin panel: `hero, bestSellers{tabs[{name, products}]}, newIn, trio, marquee, video, looks[{hotspots}], sale, compare` |
| `GET /menu` | `{nav: [{name, url, columns[{title, url, links}], colours, cards}], about: {columns}}` |
| `GET /categories/{slug}` | One page of products. `all` = every product. |
| `GET /products/{slug}` | Product page |
| `GET /pages/{slug}` | `{title, body (HTML), template}` |
| `GET /governorates` | `[{id, name, areas[{id, name, price}]}]`, only where we deliver |

Links inside `home` and `menu` are website URLs. The app opens them on its
own screens:

| URL | Screen |
|---|---|
| `/{lang}/products/{slug}` | Product |
| `/{lang}/pages/{slug}` | Page |
| `/{lang}/{slug}?colour[]=…` | Category, with the same filters |
| Anything else | The browser |

**Category filters** (query string): `q`, `sort`
(`featured|best|newest|price_asc|price_desc`), `type[]` (sub-category
slugs), `colour[]` (colour slugs), `in_stock=1`, `min` and `max` (whole EGP),
`page`.

The answer is `{category{name, slug, description, image, parent}, products[card],
pagination{total, label, current, last}, facets{types, colours[{value, label,
hex}], price{min, max}}, filters}`.

**card** = `{id, name, slug, url, price, compare_at, price_varies, image,
image_hover, swatch, colours, badge (sold_out|best|sale|new|null), in_stock,
quick_variant_id}`. A `quick_variant_id` means there is nothing to choose,
so "+" adds that variant straight away. Otherwise open the product to pick
options.

**product** = card fields plus `{short_description, description (HTML),
brand, images[{large, thumb}], colour_images{valueId: images},
attributes[{id, name, type (color|size|…), values[{id, name, hex}]}],
variants[{id, sku, price, compare_at, values[valueIds], in_stock, left}],
default_variant_id, related[card]}`.

Pick the variant whose `values` match one value of every attribute.
`left` is set only when stock is low (≤ 3), for "Only 2 left".

## Cart and wishlist (guest or signed in)

Every cart call answers with the whole cart:

```
{lines[{id, variant_id, name, slug, options, quantity, unit_price, line_total,
image, swatch, max, issue, must_remove}], count, subtotal, has_issues, upsell}
```

| | | |
|---|---|---|
| `GET /cart` | | |
| `POST /cart/items` | `variant_id, quantity? (1–10)` | 201 |
| `PATCH /cart/items/{id}` | `quantity (0–10)` | 0 removes the line |
| `DELETE /cart/items/{id}` | | |
| `GET /wishlist` | | `{ids, products[card]}` |
| `POST /wishlist/{productId}` | | Toggles: `{saved, ids}` |

The cart follows the same rules as the website. A line can hold at most 10
(and never more than the stock), and a cart at most 50 lines. Out-of-stock
or removed products come back with an `issue`. Checkout stays closed while
`has_issues` is true.

## Checkout (🔒, cash on delivery)

1. `GET /checkout?area={areaId}` gives `{idempotency_key, email, lines,
   has_issues, quote{subtotal, discount_total, shipping_total, tax_total,
   grand_total, item_count, has_area}, coupon, addresses[{id, label,
   is_default, shipping_area_id, text}], governorates, area_id,
   payment_methods: ["cod"]}`. Call it again with a new `area` to update
   shipping.
2. `POST /checkout/coupon {code}` and `DELETE /checkout/coupon`.
3. `POST /checkout` with:

   ```
   {idempotency_key, payment_method: "cod", expected_total (= quote.grand_total),
    address_id | address{first_name, last_name, phone, shipping_area_id, street,
    building, floor?, apartment?, landmark?, label?}, save_address?, customer_note?}
   ```

   The answer is 201 `{message, data: order}`.
   - Sending the same `idempotency_key` again returns the same order. Keep
     the key until you get an answer, and retry with it.
   - 422 means the price or stock changed since the quote. Fetch
     `/checkout` again and show the new totals.
   - Phone numbers are Egyptian mobiles (01x + 8 digits). Arabic digits
     are accepted.

Card payments in the app come in a later version, through Stripe's mobile SDK.

## Orders and addresses (🔒)

| | |
|---|---|
| `GET /orders?page=` | `{data[{number, status, status_label, placed_at, item_count, total, images}], meta{current, last, total}}` |
| `GET /orders/{number}` | `{number, status, status_label, placed_at, can_cancel, payment, timeline[{label, done, date}], latest_note, items[{name, options, quantity, total}], subtotal, discount, shipping, tax, total, coupon, note, address[lines]}` |
| `POST /orders/{number}/cancel` | Only while `pending`, otherwise 409 |
| `GET /addresses` | `{addresses[{id, label, is_default, deliverable, fields, area}], governorates}` |
| `POST /addresses` | Address fields (as at checkout). 201 with the list. At most 20. |
| `PUT /addresses/{id}` | Same fields |
| `DELETE /addresses/{id}` | |
| `POST /addresses/{id}/default` | |

Statuses: `pending, confirmed, processing, shipped, delivered, cancelled, returned`.
