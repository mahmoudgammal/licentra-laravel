<?php

declare(strict_types=1);

namespace Licentra\Tests;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Licentra\Laravel\Client;
use Licentra\Laravel\Events\LicenseIssued;
use Licentra\Laravel\Facades\Licentra;
use Licentra\Laravel\Jobs\IssueLicense;
use Licentra\Laravel\LicentraException;
use Licentra\Laravel\LicentraServiceProvider;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ClientTest extends TestCase
{
    private const BASE = 'https://licentra.net/api/';
    private const ORDER = ['product_id' => 'gallery', 'email' => 'sam@example.com', 'external_ref' => 'shop:42:1'];
    private const LICENSE = ['license_key' => 'demo-123', 'expires_at' => 'lifetime', 'status' => 'generated'];

    protected function getPackageProviders($app): array
    {
        return [LicentraServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['licentra.api_key' => 'test-store-key']);
        Http::preventStrayRequests();
    }

    public function test_trial_conversion_renewal_and_refund_use_the_same_key(): void
    {
        Http::fakeSequence()->push(['expires_at' => '2026-12-30'] + self::LICENSE)
            ->push(['status' => 'converted'] + self::LICENSE)
            ->pushStatus(503)->push(['status' => 'existing'] + self::LICENSE)
            ->push(['status' => 'reversed'] + self::LICENSE);
        $trial = Licentra::createAgencyTrial(['plan' => 'agency', 'days' => 14] + self::ORDER);
        $sale = ['license_key' => $trial->key, 'external_ref' => 'sale', 'plan' => 'agency'] + self::ORDER;
        self::assertSame('converted', Licentra::upgradeLicense($sale)->status);
        $renew = ['external_ref' => 'new-year'] + $sale;
        self::assertSame('existing', Licentra::renewLicense($renew)->status);
        self::assertSame('reversed', Licentra::reverseLicenseChange($renew)->status);
        Http::assertSentCount(5);
        self::assertSame('trial', Http::recorded()[0][0]['type']);
        foreach (['create', 'upgrade', 'renew', 'renew', 'reverse'] as $index => $path) {
            self::assertSame(self::BASE.'license/'.$path, Http::recorded()[$index][0]->url());
        }
    }

    public function test_renewal_requires_a_stable_payment_reference(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Licentra::renewLicense(['license_key' => 'demo-123', 'external_ref' => ''] + self::ORDER);
    }

    public function test_issue_retries_with_identical_reference_and_dispatches_result(): void
    {
        Event::fake([LicenseIssued::class]);
        Http::fakeSequence()->pushStatus(503)->push(['status' => 'existing'] + self::LICENSE);
        $license = Licentra::createLicense(self::ORDER);
        self::assertSame('demo-123', $license->key);
        self::assertSame('existing', $license->status);
        self::assertSame('lifetime', $license->expiresAt);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            self::assertSame('POST', $request->method());
            self::assertSame(self::BASE.'license/create', $request->url());
            self::assertTrue($request->hasHeader('X-Licentra-Key', 'test-store-key'));
            self::assertSame(self::ORDER, $request->data());
        }
        Event::assertDispatchedTimes(LicenseIssued::class, 1);
        Event::assertDispatched(LicenseIssued::class, fn ($e) => $e->reference === 'shop:42:1' && $e->license === $license);
    }

    public function test_catalog_customer_and_refund_contract(): void
    {
        Http::fake([
            self::BASE.'products/gallery/plans' => Http::response(['product' => 'gallery', 'plans' => [['slug' => 'pro']]]),
            self::BASE.'customer/licenses*' => Http::response([self::LICENSE]),
            self::BASE.'customer/license/demo-123*' => Http::response(self::LICENSE),
            self::BASE.'customer/deactivate' => Http::response(['success' => true]),
            self::BASE.'license/revoke' => Http::response(['license_key' => 'demo-123', 'status' => 'blocked']),
        ]);
        $client = app(Client::class);
        self::assertSame('pro', $client->plans('gallery')[0]['slug']);
        $email = 'sam+store@example.com';
        self::assertSame([self::LICENSE], $client->customerLicenses($email));
        self::assertSame(self::LICENSE, $client->customerLicense('demo-123', $email));
        $client->deactivateSite('demo-123', 9, $email);
        $client->revokeLicense('demo-123');
        Http::assertSentCount(5);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '?email=sam%2Bstore%40example.com'));
        Http::assertSent(fn (Request $r) => $r->data() === ['license_key' => 'demo-123', 'activation_id' => 9, 'email' => $email]);
        Http::assertSent(fn (Request $r) => $r->data() === ['license_key' => 'demo-123']);
    }

    public function test_reference_is_required_before_sending(): void
    {
        Http::fake();
        try {
            Licentra::createLicense(['external_ref' => ' '] + self::ORDER);
            self::fail('Missing order reference accepted');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public static function statuses(): array
    {
        return [[302, false], [401, false], [422, false], [429, true], [200, false]];
    }

    #[DataProvider('statuses')]
    public function test_unexpected_responses_are_sanitized(int $status, bool $retryable): void
    {
        Http::fake(['*' => Http::response('private response', $status)]);
        try {
            Licentra::createLicense(self::ORDER);
            self::fail('Unexpected response accepted');
        } catch (LicentraException $e) {
            self::assertSame($status, $e->status);
            self::assertSame($retryable, $e->retryable);
            self::assertStringNotContainsString('private', $e->getMessage());
            self::assertStringNotContainsString('test-store-key', $e->getMessage());
            Http::assertSentCount(1);
        }
    }

    public function test_connection_errors_are_bounded(): void
    {
        config(['licentra.retries' => 0]);
        Http::fake(['*' => Http::failedConnection()]);
        try {
            Licentra::plans('gallery');
            self::fail('Connection failure ignored');
        } catch (LicentraException $e) {
            self::assertNull($e->status);
            self::assertTrue($e->retryable);
        }
    }

    public function test_site_removal_is_never_replayed(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        try {
            Licentra::deactivateSite('demo-123', 9, 'sam@example.com');
            self::fail('Failure ignored');
        } catch (LicentraException $e) {
            self::assertFalse($e->retryable);
            Http::assertSentCount(1);
        }
    }

    public function test_queue_job_is_encrypted_and_handles_permanent_failures(): void
    {
        Http::fake(['*' => Http::response([], 422)]);
        $job = (new IssueLicense(self::ORDER))->withFakeQueueInteractions();
        self::assertInstanceOf(ShouldBeEncrypted::class, $job);
        self::assertInstanceOf(ShouldQueueAfterCommit::class, $job);
        $job->handle(app(Client::class));
        $job->assertFailedWith(LicentraException::class);
    }

    public function test_queued_issuance(): void
    {
        Event::fake([LicenseIssued::class]);
        Http::fake(['*' => Http::response(self::LICENSE)]);
        dispatch_sync(new IssueLicense(self::ORDER));
        Event::assertDispatched(LicenseIssued::class, fn ($e) => $e->license->status === 'generated');
    }

    public function test_insecure_base_url_rejected(): void
    {
        config(['licentra.base_url' => 'http://example.test/api']);
        $this->expectException(InvalidArgumentException::class);
        app(Client::class);
    }
}
