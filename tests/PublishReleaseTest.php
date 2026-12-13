<?php

declare(strict_types=1);

namespace Licentra\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Licentra\Laravel\Facades\Licentra;
use Licentra\Laravel\LicentraException;
use Licentra\Laravel\LicentraServiceProvider;
use Orchestra\Testbench\TestCase;

final class PublishReleaseTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LicentraServiceProvider::class];
    }

    public function test_signed_upload_uses_only_the_release_credential(): void
    {
        require_once __DIR__.'/../publish/PluginArchive.php';
        $dir = sys_get_temp_dir().'/plugin-'.bin2hex(random_bytes(8));
        mkdir($dir);
        $file = $dir.'.zip';
        try {
            file_put_contents($dir.'/gallery.php', "<?php\n/*\nPlugin Name: Gallery\nVersion: 1.2.0\n*/");
            \PluginArchive::build($dir, 'gallery', '1.2.0', $file);
            $pair = sodium_crypto_sign_keypair();
            $signature = \PluginArchive::sign($file, 'gallery', '1.2.0', base64_encode(sodium_crypto_sign_secretkey($pair)));
            $digest = hash_file('sha256', $file);
            self::assertTrue(sodium_crypto_sign_verify_detached(base64_decode($signature),
                "licentra-v1\ngallery\n1.2.0\n".$digest, sodium_crypto_sign_publickey($pair)));
            $token = 'lcr_'.str_repeat('a', 64);
            config(['licentra.release_token' => $token, 'licentra.api_key' => null]);
            $result = ['product' => 'gallery', 'version' => '1.2.0', 'sha256' => $digest, 'status' => 'published', 'id' => 7];
            Http::fake(function (Request $request) use ($signature, $result) {
                $body = $request->body();
                self::assertStringContainsString('filename="gallery.zip"', $body);
                self::assertStringContainsString($signature, $body);

                return Http::response($result, 201);
            });
            self::assertSame($result, Licentra::publishRelease(compact('file', 'signature') + [
                'product' => 'gallery', 'version' => '1.2.0',
            ]));
            Http::assertSent(fn (Request $r) => $r->url() === 'https://licentra.net/api/products/gallery/releases'
                && $r->hasHeader('Authorization', 'Bearer '.$token) && !$r->hasHeader('X-Licentra-Key'));
        } finally {
            unlink($dir.'/gallery.php');
            rmdir($dir);
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function test_store_key_cannot_publish(): void
    {
        config(['licentra.api_key' => 'store', 'licentra.release_token' => null]);
        Http::fake();
        $this->expectException(InvalidArgumentException::class);
        Licentra::publishRelease([]);
    }

    public function test_wrong_digest_is_rejected_without_retry(): void
    {
        config(['licentra.release_token' => 'lcr_'.str_repeat('b', 64)]);
        $data = ['product' => 'gallery', 'version' => '1.0'];
        Http::fake(['*' => Http::response($data + ['id' => 1, 'status' => 'existing', 'sha256' => 'wrong'])]);
        $this->expectException(LicentraException::class);
        try {
            Licentra::publishRelease($data + ['file' => __FILE__, 'signature' => base64_encode(str_repeat('a', 64))]);
        } finally {
            Http::assertSentCount(1);
        }
    }
}
