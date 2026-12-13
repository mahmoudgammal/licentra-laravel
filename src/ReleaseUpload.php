<?php

declare(strict_types=1);

namespace Licentra\Laravel;

use InvalidArgumentException;

/** Shared multipart contract for the Laravel client and the release action. */
final readonly class ReleaseUpload
{
    public string $file;
    public string $product;
    public string $digest;
    public array $fields;

    public function __construct(#[\SensitiveParameter] array $release)
    {
        foreach (['product', 'version', 'file', 'signature'] as $field) {
            if (!is_string($release[$field] ?? null) || trim($release[$field]) === '') {
                throw new InvalidArgumentException("Missing release field: $field.");
            }
        }

        $this->product = $release['product'];
        if (!preg_match('/^[a-z0-9_-]+$/D', $this->product)
            || !preg_match('/^\d+(\.\d+)*(-[a-zA-Z0-9.]+)?$/D', $release['version'])
            || strlen($release['version']) > 32) {
            throw new InvalidArgumentException('Invalid product slug or release version.');
        }
        if (strlen((string) base64_decode($release['signature'], true)) !== 64) {
            throw new InvalidArgumentException('Provide a base64 Ed25519 signature.');
        }
        $file = realpath($release['file']);
        if (!$file || !is_file($file) || !is_readable($file) || !filesize($file) || filesize($file) > 52428800) {
            throw new InvalidArgumentException('Provide a readable local ZIP up to 50 MiB.');
        }
        $this->file = $file;
        $this->digest = hash_file('sha256', $file);
        $fields = ['version' => $release['version'], 'signature' => $release['signature']];
        foreach (['changelog', 'minimum_plan', 'requires_wp', 'tested_wp', 'requires_php'] as $field) {
            if (isset($release[$field])) {
                if (!is_string($release[$field])) {
                    throw new InvalidArgumentException("Expected a string for $field.");
                }
                $fields[$field] = $release[$field];
            }
        }
        if (isset($release['allow_trial']) && !is_bool($release['allow_trial'])) {
            throw new InvalidArgumentException('allow_trial must be a boolean.');
        }
        $fields['allow_trial'] = !empty($release['allow_trial']) ? '1' : '0';
        $this->fields = $fields;
    }

    public function path(): string
    {
        return '/products/'.$this->product.'/releases';
    }

    public function matches(mixed $result): bool
    {
        return is_array($result)
            && is_int($result['id'] ?? null)
            && ($result['product'] ?? null) === $this->product
            && ($result['version'] ?? null) === $this->fields['version']
            && ($result['sha256'] ?? null) === $this->digest
            && in_array($result['status'] ?? null, ['published', 'existing'], true);
    }
}
