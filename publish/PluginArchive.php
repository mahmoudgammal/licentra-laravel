<?php

declare(strict_types=1);

final class PluginArchive
{
    public static function build(string $source, string $product, string $version, string $target): void
    {
        if (!is_dir($source) || !preg_match('/^[a-z0-9_-]+$/D', $product)) {
            throw new RuntimeException('Invalid plugin directory or product.');
        }
        $files = [];
        $headerFound = false;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($source) + 1));
            if ($entry->isLink() || !$entry->isFile()
                || preg_match('~(^|/)(\.|node_modules/)|\.(key|pem|p12|zip)$~i', $relative)) {
                throw new RuntimeException('Use a clean distribution directory without hidden files, links, dependencies for development or secrets.');
            }
            if (!str_contains($relative, '/') && str_ends_with($relative, '.php')) {
                $header = file_get_contents($entry->getPathname(), false, null, 0, 8192);
                if (preg_match('/^[ \t\/*#]*Plugin Name:/mi', $header)) {
                    if ($headerFound || !preg_match('/^[ \t\/*#]*Version:[ \t]*(\S+)/mi', $header, $match)
                        || $match[1] !== $version) {
                        throw new RuntimeException('Expected one plugin header matching the release version.');
                    }
                    $headerFound = true;
                }
            }
            $files[$relative] = $entry->getPathname();
        }
        if (!$headerFound) {
            throw new RuntimeException('Plugin header not found.');
        }

        ksort($files, SORT_STRING);
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create ZIP.');
        }
        foreach ($files as $relative => $sourceFile) {
            $name = $product.'/'.$relative;
            if (!$zip->addFile($sourceFile, $name) || !$zip->setMtimeName($name, 946684800)
                || !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16)) {
                throw new RuntimeException('Cannot add plugin file.');
            }
        }
        if (!$zip->close()) {
            throw new RuntimeException('Cannot finalize ZIP.');
        }
    }

    public static function sign(string $file, string $product, string $version, #[SensitiveParameter] string $encoded): string
    {
        $key = base64_decode($encoded, true);
        if (!$key || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Expected the original 64-byte signing key encoded as base64.');
        }
        $message = "licentra-v1\n$product\n$version\n".hash_file('sha256', $file);
        $signature = sodium_crypto_sign_detached($message, $key);
        sodium_memzero($key);

        return base64_encode($signature);
    }
}
