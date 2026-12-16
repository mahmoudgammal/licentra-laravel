# Licentra for Laravel

[![CI](https://github.com/mahmoudgammal/licentra-laravel/actions/workflows/ci.yml/badge.svg)](https://github.com/mahmoudgammal/licentra-laravel/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-205e50)](LICENSE)

Issue a license for each paid order line, show customers their active sites and block keys after refunds. Your Laravel application handles checkout and customer authentication. Licentra handles license issuance and activation records.

[Store API](https://licentra.net/docs/api) · [Report a bug](https://github.com/mahmoudgammal/licentra-laravel/issues/new/choose) · [Contributing](CONTRIBUTING.md) · [Security](SECURITY.md)

## Installation

Use Laravel 12 with PHP 8.2+ or Laravel 13 with PHP 8.3+. Install the stable package from [Packagist](https://packagist.org/packages/licentra/laravel).

```sh
composer require licentra/laravel
```

Upgrading from the preview? Remove the custom VCS entry if you added it for the preview (`composer config --unset repositories.licentra`), then run `composer require "licentra/laravel:~1.0"`. Keep your application's Composer lock file under version control.

Create an organization API key in [Licentra](https://licentra.net/docs/team). Store it in the Laravel server environment.

```dotenv
LICENTRA_API_KEY=replace-with-your-organization-key
```

Laravel discovers the service provider automatically. To customize the timeout or retries, run `php artisan vendor:publish --tag=licentra-config`. After configuration changes refresh your config cache and restart long-running queue workers.

## Issue a license

Call the SDK after your store confirms payment. Build the payload from a trusted order and its catalog mapping. Never forward an entire request body.

```php
use Licentra\Laravel\Facades\Licentra;

$line = [
    'product_id' => 'gallery-pro',
    'email' => $order->billing_email,
    'plan' => 'studio',
    'type' => 'paid',
    'external_ref' => "shop:order:{$order->id}:item:{$item->id}",
];

$license = Licentra::createLicense($line);

$item->update(['license_key' => $license->key]);
```

Use the product slug for `product_id`. The API also accepts `days` and `activations`. Store keys encrypted and restrict the order page to its owner.

**One reference per order line.** The reference must be unique across your Licentra organization, including all stores sharing it. Keep it stable across retries and under 192 characters. Reusing a reference for a different buyer or product can return the original key.

The result contains `key`, `expiresAt` (a timestamp string or `lifetime`) and `status` (`generated` or `existing`). These statuses describe issuance. Check the customer license for its current entitlement before redelivering an existing key.

## Customer portal and refunds

Resolve the buyer from the authenticated account. Confirm ownership of the order, license and activation in your application.

```php
$plans = Licentra::plans('gallery-pro');
$licenses = Licentra::customerLicenses($buyer->email);
$details = Licentra::customerLicense($item->license_key, $buyer->email);

// Release a site selected by the customer.
Licentra::deactivateSite($item->license_key, $activationId, $buyer->email);

// Block a key only after your store confirms the line was fully refunded.
Licentra::revokeLicense($item->license_key);
```

Catalog and customer methods return arrays. Revocation and site removal return void on success. For constructor injection, type-hint `Licentra\Laravel\Client`. Keep the API key on the server. Redact HTTP headers, URLs and response bodies in tracing tools because they may contain license keys and email addresses.

## Trial, renewal and upgrade payments

These methods are on main pending the next stable release. Deploy a server with the license lifecycle routes first. Resolve email and license ownership on the server. Use a unique reference for each order line and keep it identical on retries.

```php
$buyer = ['product_id' => 'gallery', 'email' => $customer->email];
$trial = Licentra::createAgencyTrial($buyer + [
    'plan' => 'agency', 'days' => 14, 'external_ref' => 'shop:trial:42',
]);

// After confirmed payment, convert the same key.
$identity = $buyer + ['license_key' => $trial->key];
Licentra::upgradeLicense($identity + [
    'plan' => 'starter', 'expected_type' => 'trial', 'external_ref' => 'shop:113:1',
]);

// Each subsequent payment uses its own reference.
$renewal = $identity + ['plan' => 'starter', 'external_ref' => 'shop:158:1'];
Licentra::renewLicense($renewal);
$upgrade = $identity + ['plan' => 'agency', 'expected_type' => 'paid', 'external_ref' => 'shop:204:1'];
Licentra::upgradeLicense($upgrade);

// Only if the upgrade is refunded, reuse its original reference.
Licentra::reverseLicenseChange($upgrade);
```

Trial duration is independent of the paid term. One trial is allowed per email and product. Conversion starts the paid term on payment. Paid upgrades must increase the plan rank, preserve the current expiry and accommodate the current site allowance. A renewal adds the current plan duration or an explicit positive days value to the later of now and expiry. Lifetime and blocked licenses cannot renew.

Reversals restore the prior terms of the latest outstanding change. Review conflicts (HTTP 409) manually. Revoking the original key would block all its sites.

## Queue fulfillment

For asynchronous checkout, register a listener for `LicenseIssued` in your application, then dispatch the job instead of issuing synchronously.

```php
use Licentra\Laravel\Events\LicenseIssued;
use Licentra\Laravel\Jobs\IssueLicense;
use Illuminate\Support\Facades\Event;

// In AppServiceProvider::boot()
Event::listen(LicenseIssued::class, function (LicenseIssued $event) {
    // Resolve your order line by $event->reference.
    // Persist $event->license->key and deduplicate email delivery by reference.
});

// In the payment handler, using the same $line array as above
dispatch(new IssueLicense($line));
```

The job is encrypted and dispatched after commit. Configure a queue worker. The event fires on both new and existing results, including synchronous calls. Keep listeners idempotent. For orders that may be refunded before a worker runs, use a store-specific job that reloads payment status first and reconciles refunds before delivery.

## Failure handling

Catch `Licentra\Laravel\LicentraException`. Its `status` is the HTTP status or null on connection failure. Inspect `retryable` before scheduling another attempt. Invalid local input raises `InvalidArgumentException`.

- Reads, issuance and revocation retry a connection failure or HTTP 408, 500, 502, 503 or 504 up to twice by default.
- HTTP 429 is passed back for delayed retry. The queue job allows four attempts with delays of 60, 300 and 900 seconds. Permanent API errors fail the job.
- Site deactivation never retries automatically. Reload the license to check the current state before repeating a removal.
- The default timeout is ten seconds per HTTP attempt. Adjust worker timeouts if you increase it. Use the final HTTPS API URL including `/api`. Redirects are disabled.

## Publish signed updates

Available from version 1.1.0. Requires a Licentra server with the signed release publishing API enabled. For automatic publishing from a private plugin repository see the [GitHub Action](publish/README.md).

For Laravel, register your plugin's existing verification key under the product's Laravel publishing channel. Store the resulting token in LICENTRA_RELEASE_TOKEN on the publisher only. The store key is independent. Refresh cached configuration after rotation.

```php
use Licentra\Laravel\Facades\Licentra;

$result = Licentra::publishRelease([
    'product' => 'gallery-pro',
    'version' => '1.2.0',
    'file' => storage_path('app/private/gallery-pro.zip'),
    'signature' => $detachedBase64Signature,
    'changelog' => 'Fix gallery ordering.',
    'allow_trial' => false,
]);
```

Sign the final single-folder ZIP (up to 50 MiB) offline with sign-release.php. The signature covers the product slug, version and file digest. Optional fields include minimum_plan, requires_wp, tested_wp and requires_php. A successful response includes id, product, version, sha256 and status (published or existing). After an uncertain network outcome, resend identical bytes and metadata. A conflict requires review. Never pass an untrusted path or expose the token to WordPress clients.

## Development

Run `composer install`, `composer validate --strict`, `composer test` and `composer audit`. Tests use Testbench and fake HTTP responses.

Distributed WordPress plugins use the [WordPress SDK](https://licentra.net/docs/sdk). Keep this store client and organization credentials in Laravel.

[MIT license](LICENSE)
