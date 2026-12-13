<?php

declare(strict_types=1);

use Licentra\Laravel\ReleaseUpload;

require_once __DIR__.'/../src/ReleaseUpload.php';
require_once __DIR__.'/PluginArchive.php';

function workspacePath(string $input): string
{
    $workspace = realpath((string) getenv('GITHUB_WORKSPACE'));
    $path = realpath($workspace.'/'.$input);
    if (!$workspace || !$path || !str_starts_with($path, $workspace.DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('Choose a file or subdirectory inside the workspace.');
    }

    return $path;
}

$tmp = null;
$failed = false;
try {
    $token = (string) getenv('LICENTRA_RELEASE_TOKEN');
    $dryRun = getenv('LC_DRY_RUN') === 'true';
    if (!$dryRun && !preg_match('/^lcr_[a-f0-9]{64}$/D', $token)) {
        throw new RuntimeException('Set LICENTRA_RELEASE_TOKEN for this product.');
    }
    $product = (string) getenv('LC_PRODUCT');
    $version = preg_replace('/^v/', '', (string) getenv('LC_VERSION'));
    $directory = (string) getenv('LC_DIRECTORY');
    $archive = (string) getenv('LC_ARCHIVE');
    $signature = (string) getenv('LC_SIGNATURE');
    $trial = (string) getenv('LC_ALLOW_TRIAL');
    if (($directory === '') === ($archive === '') || !in_array($trial, ['true', 'false'], true)) {
        throw new RuntimeException('Set exactly one source and a boolean allow-trial value.');
    }
    if ($directory !== '') {
        if ($signature !== '') {
            throw new RuntimeException('A detached signature requires archive mode.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'licentra-');
        $file = $tmp;
        PluginArchive::build(workspacePath($directory), $product, $version, $file);
        $signature = PluginArchive::sign($file, $product, $version, (string) getenv('LICENTRA_SIGNING_KEY'));
    } else {
        $file = workspacePath($archive);
    }
    $data = compact('product', 'version', 'file', 'signature');
    $data['allow_trial'] = $trial === 'true';
    foreach (['changelog', 'minimum_plan', 'requires_wp', 'tested_wp', 'requires_php'] as $field) {
        $value = (string) getenv('LC_'.strtoupper($field));
        if ($value !== '') {
            $data[$field] = $value;
        }
    }

    $upload = new ReleaseUpload($data);
    if ($dryRun) {
        file_put_contents(getenv('GITHUB_OUTPUT'), "sha256={$upload->digest}\n", FILE_APPEND);
        echo "Checked $product $version locally. No upload sent.\n";
        return;
    }
    $curl = curl_init('https://licentra.net/api'.$upload->path());
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer '.$token],
        CURLOPT_POSTFIELDS => $upload->fields + ['file' => new CURLFile($file, 'application/zip', $product.'.zip')],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 180,
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $result = json_decode((string) $body, true);
    if (!in_array($status, [200, 201], true) || !$upload->matches($result)) {
        throw new RuntimeException("Publication failed (HTTP $status). Check the product, token, signature and version.");
    }
    file_put_contents(getenv('GITHUB_OUTPUT'), "id={$result['id']}\nsha256={$upload->digest}\n", FILE_APPEND);
    echo "Release {$result['id']} {$result['status']} for $product $version.\n";
} catch (Throwable $e) {
    $failed = true;
    $message = $e instanceof RuntimeException || $e instanceof InvalidArgumentException
        ? $e->getMessage() : 'Check the PHP runtime and publishing inputs.';
    fwrite(STDERR, "Licentra: $message\n");
} finally {
    if ($tmp && is_file($tmp)) {
        unlink($tmp);
    }
}
exit($failed ? 1 : 0);
