<?php

declare(strict_types=1);

namespace Licentra\Laravel;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use Licentra\Laravel\Events\LicenseIssued;
use SensitiveParameter;

final class Client
{
    public function __construct(
        private readonly Factory $http,
        private readonly Dispatcher $events,
        #[SensitiveParameter] private readonly string $apiKey,
        private readonly string $baseUrl = 'https://licentra.net/api',
        private readonly int $timeout = 10,
        private readonly int $retries = 2,
        #[SensitiveParameter] private readonly string $releaseToken = '',
    ) {
        if ($releaseToken === '' && !preg_match('/^\S+$/D', $apiKey)) {
            throw new InvalidArgumentException('Configure LICENTRA_API_KEY.');
        }
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || parse_url($baseUrl, PHP_URL_SCHEME) !== 'https'
            || strpbrk($baseUrl, '@?#') !== false) {
            throw new InvalidArgumentException('Use an HTTPS API base URL without credentials, query or fragment.');
        }
        if ($timeout < 1 || $timeout > 60 || $retries < 0 || $retries > 3) {
            throw new InvalidArgumentException('Use 1–60 seconds and 0–3 retries.');
        }
    }

    /** @param array{product_id:string,email:string,external_ref:string,plan?:string,type?:string,days?:int,activations?:int} $order */
    public function createLicense(#[SensitiveParameter] array $order): LicenseResult
    {
        foreach (['product_id', 'email', 'external_ref'] as $field) {
            if (!is_string($order[$field] ?? null) || trim($order[$field]) === '') {
                throw new InvalidArgumentException("Missing order field: $field.");
            }
        }
        if (mb_strlen($order['external_ref']) > 191 || trim($order['external_ref']) !== $order['external_ref']) {
            throw new InvalidArgumentException('Use a stable order line reference of up to 191 characters without surrounding whitespace.');
        }

        $data = $this->request('POST', 'license/create', $order);
        if (!is_string($data['license_key'] ?? null) || $data['license_key'] === ''
            || !is_string($data['expires_at'] ?? null)
            || !in_array($data['status'] ?? null, ['generated', 'existing'], true)) {
            throw new LicentraException(200);
        }
        $license = new LicenseResult($data['license_key'], $data['status'], $data['expires_at']);
        $this->events->dispatch(new LicenseIssued($order['external_ref'], $license));

        return $license;
    }

    public function createAgencyTrial(#[SensitiveParameter] array $order): LicenseResult
    {
        if (empty($order['plan']) || !is_int($order['days'] ?? null) || $order['days'] < 1 || $order['days'] > 365) {
            throw new InvalidArgumentException('Provide a trial plan and 1 to 365 days.');
        }

        return $this->createLicense(['type' => 'trial'] + $order);
    }

    public function renewLicense(#[SensitiveParameter] array $payment): LicenseResult
    {
        return $this->changeLicense('renew', $payment, ['renewed', 'existing']);
    }

    public function upgradeLicense(#[SensitiveParameter] array $payment): LicenseResult
    {
        return $this->changeLicense('upgrade', $payment, ['upgraded', 'converted', 'existing']);
    }

    public function reverseLicenseChange(#[SensitiveParameter] array $payment): LicenseResult
    {
        return $this->changeLicense('reverse', $payment, ['reversed']);
    }

    private function changeLicense(string $operation, #[SensitiveParameter] array $payment, array $statuses): LicenseResult
    {
        $required = ['product_id', 'email', 'license_key', 'external_ref'];
        if ($operation === 'upgrade') {
            $required[] = 'plan';
        }
        foreach ($required as $field) {
            $value = $payment[$field] ?? null;
            if (!is_string($value) || $value === '' || trim($value) !== $value) {
                throw new InvalidArgumentException("Invalid payment field: $field.");
            }
        }
        if (mb_strlen($payment['external_ref']) > 191) {
            throw new InvalidArgumentException('Payment reference exceeds 191 characters.');
        }
        $data = $this->request('POST', 'license/'.$operation, $payment);
        if (($data['license_key'] ?? null) !== $payment['license_key']
            || !is_string($data['expires_at'] ?? null) || !in_array($data['status'] ?? null, $statuses, true)) {
            throw new LicentraException(200);
        }

        return new LicenseResult($data['license_key'], $data['status'], $data['expires_at']);
    }

    public function revokeLicense(#[SensitiveParameter] string $key): void
    {
        $data = $this->request('POST', 'license/revoke', ['license_key' => $key]);
        if (($data['status'] ?? null) !== 'blocked' || ($data['license_key'] ?? null) !== $key) {
            throw new LicentraException(200);
        }
    }

    public function plans(string $product): array
    {
        $data = $this->request('GET', 'products/'.$this->segment($product).'/plans');
        if (($data['product'] ?? null) !== $product || !is_array($data['plans'] ?? null) || !array_is_list($data['plans'])) {
            throw new LicentraException(200);
        }

        return $data['plans'];
    }

    public function customerLicenses(#[SensitiveParameter] string $email): array
    {
        $data = $this->request('GET', 'customer/licenses', ['email' => $email]);
        if (!array_is_list($data)) {
            throw new LicentraException(200);
        }

        return $data;
    }

    public function customerLicense(#[SensitiveParameter] string $key, #[SensitiveParameter] string $email): array
    {
        $data = $this->request('GET', 'customer/license/'.$this->segment($key), ['email' => $email]);
        if (($data['license_key'] ?? null) !== $key) {
            throw new LicentraException(200);
        }

        return $data;
    }

    public function deactivateSite(#[SensitiveParameter] string $key, int $activationId, #[SensitiveParameter] string $email): void
    {
        // A second removal could report "not found" after a lost first response.
        $data = $this->request('POST', 'customer/deactivate', [
            'license_key' => $key, 'activation_id' => $activationId, 'email' => $email,
        ], false);
        if (($data['success'] ?? null) !== true) {
            throw new LicentraException(200);
        }
    }

    /** @return array{id:int,product:string,version:string,sha256:string,status:string} */
    public function publishRelease(#[SensitiveParameter] array $release): array
    {
        if (!preg_match('/^lcr_[a-f0-9]{64}$/D', $this->releaseToken)) {
            throw new InvalidArgumentException('Configure a product-specific LICENTRA_RELEASE_TOKEN.');
        }
        $upload = new ReleaseUpload($release);
        $stream = fopen($upload->file, 'rb');
        if (!$stream) {
            throw new InvalidArgumentException('Unable to open ZIP.');
        }

        try {
            $response = $this->http->acceptJson()->withoutRedirecting()
                ->connectTimeout(5)->timeout(max(120, $this->timeout))
                ->withToken($this->releaseToken)
                ->attach('file', $stream, $upload->product.'.zip', ['Content-Type' => 'application/zip'])
                ->post(rtrim($this->baseUrl, '/').$upload->path(), $upload->fields);
        } catch (ConnectionException) {
            throw new LicentraException(null, true);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if (!$response->successful() || !$upload->matches($response->json())) {
            throw new LicentraException($response->status(), in_array($response->status(), [408, 429, 500, 502, 503, 504], true));
        }

        return $response->json();
    }

    private function segment(#[SensitiveParameter] string $value): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
            throw new InvalidArgumentException('Invalid product slug or license key.');
        }

        return $value;
    }

    private function request(string $method, #[SensitiveParameter] string $path, #[SensitiveParameter] array $data = [], bool $replay = true): array
    {
        if (!preg_match('/^\S+$/D', $this->apiKey)) {
            throw new InvalidArgumentException('Configure LICENTRA_API_KEY.');
        }
        for ($attempt = 0; ; $attempt++) {
            try {
                $response = $this->http->asJson()->acceptJson()->withoutRedirecting()
                    ->connectTimeout(min(5, $this->timeout))->timeout($this->timeout)
                    ->withHeaders(['X-Licentra-Key' => $this->apiKey])
                    ->send($method, rtrim($this->baseUrl, '/').'/'.$path, [
                        ($method === 'GET' ? 'query' : 'json') => $data,
                    ]);
                $status = $response->status();
                if ($response->successful()) {
                    $decoded = $response->json();
                    if (!is_array($decoded)) {
                        throw new LicentraException($status);
                    }

                    return $decoded;
                }
            } catch (ConnectionException) {
                $status = null;
            }

            $transient = in_array($status, [null, 408, 500, 502, 503, 504], true);
            if (!$replay || !$transient || $attempt >= $this->retries) {
                throw new LicentraException($status, $replay && ($transient || $status === 429));
            }
            usleep(200000 * (2 ** $attempt));
        }
    }

    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl];
    }
}
