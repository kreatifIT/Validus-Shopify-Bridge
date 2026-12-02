# kreatif/validus-shopify-bridge

Synchronizes products, prices and stock from the [Validus](https://registri.wine) ERP into Shopify, and reports paid Shopify orders back to Validus.

Framework-agnostic within the Laravel ecosystem: no dependency on Statamic or any particular Shopify integration package, so it works the same way for any client running Validus + Shopify.

## What it does

- **Product import** (`artisan validus-shopify:sync-products`): fetches the Validus catalog, groups the flat per-vintage/per-format rows into Shopify products with variants, and creates/updates them in Shopify (price, SKU, stock).
- **Order export**: listens for a Shopify `orders/paid` webhook, converts the order into the JSON shape Validus expects, and reports it - once, even if Shopify redelivers the webhook.
- **Payouts** (`PayoutReader`): reads Shopify Payments payouts with the charges, refunds and fees they're made of, for a consuming app to report (it sends nothing itself).

## Onboarding a new client

Every client gets its own install of this package in its own app (own `.env`, own `validus_shopify_product_map`, own webhook) - nothing is shared between clients. Work through this list once per client; each step links to the section with the details.

**Clarify with the client and Validus first**

- [ ] A Validus API key for this client, with an active e-commerce price list on Validus' side (otherwise Validus answers `Listino ecommerce attivo non trovato`). Confirm the API base URL along with it.
- [ ] The client's product code layout - which digits are the product, which the vintage. Set `grouping` to match, or bind an own `VariantGroupingStrategy` if it doesn't fit ([Product code format](#product-code-format)). Run the collision snippet from [Troubleshooting](#the-variant-x--y-already-exists-please-change-at-least-one-option-value) against their catalog before the first sync.
- [ ] Every payment gateway the shop uses and the Validus payment code for it ([Payment codes](#payment-codes)) - an unmapped gateway fails the order export.

**In Shopify Admin**

- [ ] A custom app with the scopes `read_products`, `write_products`, `read_inventory`, `write_inventory` and `read_orders`; add `read_shopify_payments_accounts` and `read_shopify_payments_payouts` if the app uses `PayoutReader`. Reinstall the app after changing scopes.
- [ ] Whether the shop's prices include tax (`taxesIncluded`) - sets `VALIDUS_SHOPIFY_PRICES_INCLUDE_TAX` ([Prices](#prices)).
- [ ] The location stock is written to - `VALIDUS_SHOPIFY_LOCATION_ID` ([Configuration](#configuration)).
- [ ] If the shop already has products: the exact option names they use for vintage and format - `shopify.option_names` (case-sensitive).
- [ ] For Italian private customers: Shopify's codice fiscale field switched on at checkout ([Codice fiscale](#codice-fiscale)), or Validus rejects those orders.

**In the client's app**

- [ ] [Installation](#installation), including the skill for Claude Code.
- [ ] Secrets in the app's `.env`: `VALIDUS_API_KEY`, the Admin API token, and the app's **Client secret** as webhook secret (not the `shpat_...` token).
- [ ] A real queue with a worker, or knowingly `sync` ([If an order export fails](#if-an-order-export-fails)).
- [ ] Listeners on `OrderExportFailed` and `ProductSyncGroupFailed` if someone should be alerted - the package notifies nobody itself.
- [ ] Whether the webhook/request payloads (personal data) may sit on disk - otherwise set the `*_log_disk` to `null` ([Seeing exactly what was sent](#seeing-exactly-what-was-sent)).

**First sync and go-live**

- [ ] Shop with existing products: `validus-shopify:diff`, then `validus-shopify:link-existing --dry-run` and `validus-shopify:link-existing` ([Adopting a Shopify catalog](#adopting-a-shopify-catalog-that-already-has-products-in-it)) - otherwise the first sync creates duplicates.
- [ ] `validus-shopify:sync-products --dry-run`, check the table with the client, then the real sync and the schedule ([Running the product sync](#running-the-product-sync)).
- [ ] Register the `orders/paid` webhook - once, not both as app subscription and under *Notifications* ([Webhook setup](#webhook-setup)).
- [ ] One test order end to end: compare `validus-order-requests/<orderId>.json` with what arrived in Validus.

## Installation

```bash
composer require kreatif/validus-shopify-bridge
php artisan vendor:publish --tag=validus-shopify-config
php artisan vendor:publish --tag=validus-shopify-skill
php artisan migrate
```

The second `vendor:publish` puts the skill for Claude Code into `.claude/skills/validus-shopify-bridge/SKILL.md` (see [Using with Claude Code](#using-with-claude-code)).

## Configuration

All settings live in `config/validus-shopify.php` / your `.env`. If a Shopify package (like `statamic-rad-pack/shopify`) is already installed, the `SHOPIFY_*` variables it already uses are picked up automatically - only the `VALIDUS_*` variables are required beyond that:

```env
VALIDUS_API_URL=https://registri.wine/ecommerce_bridge
VALIDUS_API_KEY=

# Only needed if no other Shopify package already sets these:
# SHOPIFY_APP_URL=your-shop.myshopify.com
# SHOPIFY_ADMIN_TOKEN=
# SHOPIFY_WEBHOOK_SECRET=

VALIDUS_SHOPIFY_LOCATION_ID=
```

`VALIDUS_SHOPIFY_LOCATION_ID` is the Shopify location inventory gets written to. Find it once via the Shopify Admin GraphQL explorer:

```graphql
query { locations(first: 5) { nodes { id name } } }
```

Either the bare numeric id (as it appears in the Shopify Admin URL) or the full `gid://shopify/Location/...` string from that query works - the package normalizes it either way.

### Product code format

`config('validus-shopify.grouping')` controls how `code.code` (e.g. `"56070025"`) is split into a grouping key and a vintage year. The defaults assume a common layout: first 2 digits = product, last 2 digits = vintage (with a `20` century prefix). The digits in between are intentionally ignored - bottle size/format comes from the separate `code.bottleCapacity` + `code.measureUnit` API fields instead. Confirm the exact digit layout with your customer; if their Validus code scheme doesn't fit this pattern at all, supply your own `Kreatif\ValidusShopifyBridge\Grouping\VariantGroupingStrategy` implementation and bind it in your own service provider instead of `ProductCodeGroupingStrategy`.

### Payment codes

`config('validus-shopify.payment_code_map')` maps a Shopify payment gateway name (`payment_gateway_names` on the order) to the payment code Validus expects, e.g.:

```php
'payment_code_map' => [
    'shopify_payments' => 'CC',
],
```

An order paid through a gateway that isn't in this map fails the export job rather than guessing - add the missing gateway here.

### Prices

Validus delivers `price.fullPrice` **net** (excl. VAT). Whether that needs to be grossed up before writing to Shopify depends on the shop's own tax settings (`taxesIncluded`) - **verify this in Shopify Admin before going live**, then set:

```env
VALIDUS_SHOPIFY_PRICES_INCLUDE_TAX=true
```

to gross up using each product's own `tax.rate` from Validus. Defaults to `false` (price passed through unchanged).

## Webhook setup

In Shopify Admin, register a webhook for the **`orders/paid`** topic (not `orders/create` - Validus only wants orders reported once they're paid) pointing at:

```
POST https://your-app.example/webhook/order
```

The route is protected by an HMAC signature check against `SHOPIFY_WEBHOOK_SECRET` (see `Kreatif\ValidusShopifyBridge\Http\Middleware\VerifyShopifyWebhookSignature`).

### If an order export fails

`ExportOrderToValidusJob` retries a failed export up to 5 times with a backoff (10s, 30s, 60s, 5m, 15m) - but that only actually happens on a real queue with a worker running (`database`, `redis`, ...). On `QUEUE_CONNECTION=sync` (Laravel's default, and a common choice for a small store), there is no queue to retry from: the job runs once, synchronously, inside the webhook request, and a failure is returned to Shopify as a non-2xx response - Shopify's own webhook redelivery becomes the only retry mechanism at that point. Point `QUEUE_CONNECTION` at a real driver with a worker process if you want this package's own retry/backoff to do anything.

Once retries (real or Shopify's) are exhausted, a `Kreatif\ValidusShopifyBridge\Events\OrderExportFailed` event fires, carrying the Shopify order ID, the human-readable order number (e.g. `#A2`), and the exception. As with `ProductSyncGroupFailed`, the package doesn't notify anyone itself - bind a listener in the consuming app if you want an alert (email, Slack, ...).

### Seeing exactly what was sent

Every order export writes two files to the `local` disk, both keyed by the Shopify order id (a redelivery/retry overwrites its file, so it's always the latest attempt) - useful to compare what Shopify actually sent against what went to Validus, without reconstructing either from logs by hand:

- `validus-order-webhooks/<orderId>.json` - the raw `orders/paid` webhook payload, as Shopify sent it.
- `validus-order-requests/<orderId>.json` - the JSON payload `ValidusClient::createOrder()` sends to Validus.

Where that actually lands on disk depends on the consuming app's own `local` disk root in `config/filesystems.php` - `storage/app/private/` by default on Laravel 11+, `storage/app/` on older apps. Check that config (or `Storage::disk('local')->path('')`) rather than assuming - don't take a file's absence at `storage/app/...` as this feature being broken.

Configurable via `config('validus-shopify.order_export')`:

```php
'order_export' => [
    'webhook_log_disk' => env('VALIDUS_ORDER_EXPORT_WEBHOOK_LOG_DISK', 'local'),
    'webhook_log_directory' => env('VALIDUS_ORDER_EXPORT_WEBHOOK_LOG_DIRECTORY', 'validus-order-webhooks'),

    'request_log_disk' => env('VALIDUS_ORDER_EXPORT_REQUEST_LOG_DISK', 'local'),
    'request_log_directory' => env('VALIDUS_ORDER_EXPORT_REQUEST_LOG_DIRECTORY', 'validus-order-requests'),
],
```

Both contain the customer's name, address, email and phone - set the respective `*_log_disk` to `null` to turn either off if that shouldn't sit on disk for a given install.

### Discounts

Each line item is sent with its original, pre-discount `unitPriceNet` (that's what Shopify's `line_items[].price` is). How the discount itself is reported depends on what it targets, read off Shopify's order-level `discount_applications[].target_selection`:

- **Product-specific** (`target_selection: "entitled"`/`"explicit"` - a discount that only applies to certain products): folded into that line's `discountPercent`, computed from Shopify's `discount_allocations` for that line. Validus is expected to apply the percentage itself rather than being sent an already-discounted unit price.
- **Cart-wide** (`target_selection: "all"` - a discount code or automatic discount that applies to the whole order, e.g. "10% off everything"): reported as its own position instead - `productId`/`code` left null, `unitPriceNet` the negative discount amount, `quantity: 1` - rather than being spread across every product's `discountPercent`. One position per such discount (an order can combine more than one, e.g. a code plus an automatic discount stacking).

The order-level `discountAmount` is Shopify's `total_discounts` as-is either way, regardless of how the corresponding item(s) above ended up reporting it.

### Business customers

Standard Shopify checkout (i.e. not the Shopify Plus B2B feature - a separate, paid-tier concept with its own company accounts and wholesale checkout) has no "is this a business" toggle. The only signal available is whatever the customer typed into the free-text **Company** field on their billing (falling back to shipping) address.

Validus rejects a company without a VAT number (`Per type company specificare vatNumber`), and there's no VAT-number field anywhere in checkout or account. So:

- **Without a VAT number** (always, with Shopify's standard checkout): `customer.type` is `"person"`, `companyName` and `vatNumber` are null. The company only appears on the shipping address, in front of the street (`"Ristorante Da Mario, Via Roma 1"`) - Validus' addresses have no field of their own for it.
- **With a VAT number** - only if a subclass overrides `OrderExportService::vatNumber()`, e.g. to read it from a cart attribute: `"company"` with the company name and VAT number. The shipping address carries the company in front of the street either way.

## Reading Shopify Payments payouts

`Kreatif\ValidusShopifyBridge\Shopify\PayoutReader` reads what Shopify Payments transferred to the shop's bank account in a date range, and which balance transactions (charges, refunds, fees, adjustments, ...) each payout is made of. It only reads - building a report or mail out of it is up to the consuming app:

```php
use Kreatif\ValidusShopifyBridge\Shopify\PayoutReader;

$payouts = app(PayoutReader::class)->payoutsIssuedBetween(
    now()->subWeek()->startOfWeek(),
    now()->subWeek()->endOfWeek(),
);

foreach ($payouts as $payout) {
    // $payout: id, legacyId, issuedAt (CarbonImmutable), status (PAID, SCHEDULED, FAILED, CANCELED),
    // transactionType (DEPOSIT, WITHDRAWAL), net, currency, transactions
    foreach ($payout['transactions'] as $transaction) {
        // $transaction: id, type (CHARGE, REFUND, ADJUSTMENT, ...), date (CarbonImmutable),
        // orderName (e.g. "#1020", null without an order), amount, fee, net, currency, adjustmentReason
    }
}
```

- Both days of the range are included, in the timezone of the dates passed in; `issuedAt` and `date` come back in that timezone too. Payouts are sorted oldest first.
- Amounts are Shopify's decimal strings (`"48.80"`), unrounded and unformatted.
- Needs the **`read_shopify_payments_accounts`** and **`read_shopify_payments_payouts`** access scopes on the Admin API token - without them Shopify answers `Access denied for shopifyPaymentsAccount field`.
- Only Shopify Payments: orders paid through any other gateway (PayPal, bank transfer, ...) never appear in a payout.

## Running the product sync

```bash
# Preview what would be created/updated, without writing anything to Shopify:
php artisan validus-shopify:sync-products --dry-run

# Actually sync:
php artisan validus-shopify:sync-products
```

`--dry-run` prints a table of every product/variant it would touch - whether it's a new Shopify product or an update to an already-mapped one, the SKU, vintage, format and price it would write - and a summary count. Nothing is sent to Shopify in this mode; run it before the first real sync (and after any config change) to check the output looks right rather than finding out by looking at the live catalog.

Schedule it in `routes/console.php` or `bootstrap/app.php` if it should run automatically, e.g.:

```php
Schedule::command('validus-shopify:sync-products')->hourly();
```

### Deactivating products Validus stops listing

Every real (non-dry-run) sync also checks already-linked variants against the current Validus catalog. A variant whose Validus product has disappeared entirely (discontinued, or removed by mistake) is made unavailable to buy:

- inventory tracking is turned on if it wasn't already (an untracked variant is always purchasable no matter what, so this is required for the next two steps to actually do anything),
- stock is set to 0,
- `inventoryPolicy` is set to `DENY` so it can't be oversold in the meantime.

If that was the *only* Shopify variant still mapped to a given product, the whole product is also set to `ARCHIVED`. A product with other, still-current variants (e.g. a different vintage) is left alone - only the specific removed variant is touched.

Nothing is deleted, and `sync-products` never un-links a `validus_shopify_product_map` row on its own: if Validus starts listing the product again and it's synced, the existing mapping is reused (updated, not duplicated). The variant's inventory policy/stock is **not** automatically restored on reactivation though - flip that back manually in Shopify Admin once confirmed.

This is controlled by the `deactivation` config block:

```php
'deactivation' => [
    'enabled' => env('VALIDUS_SHOPIFY_AUTO_DEACTIVATE', true),
    'max_removed_ratio' => (float) env('VALIDUS_SHOPIFY_MAX_REMOVED_RATIO', 0.5),
],
```

`max_removed_ratio` is a safety net: if the share of already-linked products that would be deactivated in one run exceeds it, the whole deactivation step is skipped for that run (the rest of the sync still happens normally) and a warning is logged instead. This is meant to catch a bad or partial Validus response - an API hiccup that doesn't throw, or a temporarily incomplete price list - being mistaken for a mass discontinuation; a real, large batch of intentional discontinuations would need `max_removed_ratio` raised (or the deactivation step run manually after reviewing `validus-shopify:diff`). Requires `shopify.location_id` to be set - silently does nothing without it, same as inventory quantity syncing.

`validus-shopify:diff` reports the same "in Shopify but missing from Validus" set read-only, without writing anything - useful to check what a sync *would* deactivate ahead of time, or to audit it independent of the schedule.

New variants are imported **without** inventory tracking enabled (a manual, per-variant decision in Shopify Admin). Once a variant is flipped to tracked in Shopify, subsequent syncs push `qtyInStock` for it automatically.

### Logging

Every `sync-products` run (dry or real) writes to a `validus-shopify` log channel, registered automatically (no `config/logging.php` changes needed) using Laravel's `daily` driver - `storage/logs/validus-shopify-YYYY-MM-DD.log`, one line per product group (created/updated/skipped, with the SKU/vintage/format/price it wrote) plus a run summary and, when it happens, the deactivation result. This is what you'd tail to answer "what did the last import actually do" - the console output itself is gone the moment the (usually scheduled, unattended) command finishes.

Rotation is handled by the `daily` driver itself (old files past the retention window are deleted automatically, no external logrotate needed):

```env
VALIDUS_SHOPIFY_LOG_LEVEL=info   # default
VALIDUS_SHOPIFY_LOG_DAYS=30      # default
```

Define your own `logging.channels.validus-shopify` in the consuming app's own config if you'd rather ship these logs somewhere else (Papertrail, Slack, etc.) - the package only registers this default when the app hasn't already defined that channel itself.

### A failing product doesn't stop the rest of the sync

Each Validus product group (one Shopify product, e.g. all vintages/formats of one wine) is synced independently. If a group fails - most commonly Shopify rejecting a `productSet` call because two distinct Validus products collide on the same option values, see [Troubleshooting](#troubleshooting) below - that one group is skipped, `sync-products` prints it and exits non-zero, but every other group and the deactivation step still run. A `Kreatif\ValidusShopifyBridge\Events\ProductSyncGroupFailed` event fires for each failure, carrying the group key, product title, the Validus product codes (SKUs) in that group, and the exception - the SKUs are what you'd actually look up in Validus, the group key alone is just the grouping prefix. The package doesn't send any notification itself, so bind a listener in the consuming app if you want one (email, Slack, etc.).

## Adopting a Shopify catalog that already has products in it

`sync-products` only ever consults its own `validus_shopify_product_map` table to decide whether a Validus product is new (create) or already known (update) - it never checks Shopify itself. If the store already has products in it from before this package was introduced (imported manually, or by a previous process) and they happen to share a SKU with a Validus product, the first real sync would create a **duplicate** product for every one of them instead of updating the existing one, since nothing is mapped yet.

Before running the first real sync on such a store, check for this and link any matches:

```bash
# See what a real sync would do beyond sync-products --dry-run: which SKUs already
# exist in Shopify but aren't linked yet (would become duplicates), which are
# genuinely new, and which already-linked variants have a price different from Validus:
php artisan validus-shopify:diff

# Also list variants that are linked and unchanged:
php artisan validus-shopify:diff --all

# Link every Validus product to its already-existing Shopify variant by matching SKU
# (writes to validus_shopify_product_map only, never touches Shopify itself):
php artisan validus-shopify:link-existing --dry-run
php artisan validus-shopify:link-existing
```

Run `link-existing` once per store as part of onboarding it onto this package (a store with no pre-existing catalog can skip it - `sync-products` alone is enough). `diff` is safe to run at any time afterwards too, e.g. to spot-check for price drift or for a `diff`-listed product that Validus stopped returning entirely (`sync-products` only ever adds/updates a mapping, never removes one, so a discontinued product stays untouched in Shopify until someone acts on it manually).

## Troubleshooting

### `Access denied for productSet field. Required access: 'write_products' access scope`

The Shopify Admin API token doesn't have the scopes this package needs. Fix it in Shopify Admin, not in code:

1. *Settings → Apps and sales channels → Develop apps* → open the app the `SHOPIFY_ADMIN_TOKEN` belongs to.
2. Tab **"Configuration"** → **"Admin API integration"** → *Edit* the API scopes.
3. Enable at least **`write_products`** (covers `productSet`, `productVariantsBulkUpdate`, `productUpdate`) and **`write_inventory`** (covers `inventorySetQuantities`, `inventoryItemUpdate`, both used by the deactivation step). Add **`read_products`** / **`read_inventory`** too, for the read-only lookups (`variantsBySku`, `variantInventoryState`).
4. Save, then **reinstall the app** - Shopify only issues a token with the new scopes after a reinstall, changing the scope list alone isn't enough. The existing `SHOPIFY_ADMIN_TOKEN` value usually stays valid (same token, now with more scopes); double check it on the same screen right after.

If the error persists after reinstalling with the right scopes, the second half of the message ("the user must have a permission to create products") points at the *Shopify staff account* that installed/owns the app rather than the token itself - on Shopify Plus stores with locked staff permissions, that account also needs the "Products" permission.

### `The variant 'X / Y' already exists. Please change at least one option value.`

Two **distinct** Validus products (different `id`) resolve to the same Shopify option values (vintage + format) under the configured `VariantGroupingStrategy` - `productSet` then tries to create two variants with an identical option combination on the same product, which Shopify rejects. This is a data problem, not something to silently work around: find out from Validus/the customer what actually distinguishes the two products (a code digit the grouping strategy currently ignores, a packaging/lot difference, or simply a duplicate/erroneous entry that Validus should remove) before deciding how to disambiguate them - guessing risks silently merging or mispricing a real product.

To find every colliding pair for a given `VariantGroupingStrategy` ahead of time:

```php
$grouping = app(\Kreatif\ValidusShopifyBridge\Grouping\VariantGroupingStrategy::class);
$byKey = collect(app(\Kreatif\ValidusShopifyBridge\Clients\ValidusClient::class)->getProducts())
    ->groupBy(fn ($p) => $grouping->groupKey($p));

foreach ($byKey as $key => $group) {
    foreach ($group->groupBy(fn ($p) => $grouping->vintageYear($p).'/'.($p['code']['bottleCapacity'] ?? '?')) as $combo => $items) {
        if ($items->count() > 1) {
            echo "{$key} {$items->first()['name']} - {$combo}: ".$items->pluck('code.code')->implode(', ').PHP_EOL;
        }
    }
}
```

If one of the two colliding codes already exists in Shopify as its **own separate product** - e.g. someone manually split it out before, or it's a special multi-bottle listing Validus' data doesn't distinguish from the single-bottle one - `sync-products` leaves that one alone and only syncs the rest of the group, instead of trying to also fold it in as a duplicate variant. This is logged as `Skipped product code(s) already listed as a separate Shopify product` and shown in `--dry-run` output; it's not a fix for the underlying ambiguity, just avoids clobbering an existing, presumably deliberate listing.

That only helps once one side of the collision already has its own product, though - if **neither** code exists in Shopify yet, there's nothing to disambiguate by, and `productSet` still rejects the whole batch. In that case `sync-products` skips the affected group entirely (see [above](#a-failing-product-doesnt-stop-the-rest-of-the-sync)) rather than guessing which of the two to keep.

## Known open items

These are deliberately left unhandled rather than guessed at - the corresponding code path throws instead of sending incomplete data:

- Payment gateways not yet listed in `payment_code_map`.
- A Shopify order line item that *has* a `variant_id` but no matching `ProductMap` entry - a real Shopify product that was never imported from Validus. A line item without any `variant_id` at all (gift card, manual draft-order line, voucher) is *not* in this list: it's reported to Validus with `productId`/`code` left null, since Validus accepts a line item without a product code.

### Codice fiscale

Validus refuses an Italian private customer without a codice fiscale (`400 … "Per i clienti privati italiani specificare codice fiscale"`). The package sends the one the customer entered in Shopify's own checkout field for it - the localized field `TAX_CREDENTIAL_IT`, which the shop has to switch on (Shopify setting or an app that makes it required). The `orders/paid` webhook doesn't carry that field, so for orders with an Italian billing address `ExportOrderToValidusJob` looks it up through the Admin GraphQL API (`OrderLocalizedFields`, needs `read_orders`) before building the payload. Without a value `fiscalId` stays null, and Validus rejects the order.

## Using with Claude Code

`skills/validus-shopify-bridge/SKILL.md` covers the failure modes in this README that are easy to misdiagnose as a code bug (missing Shopify API scopes, an option-name mismatch, a Validus-side config error, colliding product codes, ...). Composer packages aren't scanned for skills on their own, so publish it into the consuming app, where Claude Code picks it up automatically:

```bash
php artisan vendor:publish --tag=validus-shopify-skill
```

After a package update, publish it again with `--force` so the app's copy matches the installed version - commit the published file with the app.

## Testing

```bash
composer test
```

Uses Orchestra Testbench + `Http::fake()` against both the Validus API and the Shopify Admin GraphQL API (no third-party Shopify SDK involved, so both go through Laravel's own HTTP client and are equally fakeable).
