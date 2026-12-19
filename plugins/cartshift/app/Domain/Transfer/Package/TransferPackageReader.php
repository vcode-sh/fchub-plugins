<?php

declare(strict_types=1);

namespace CartShift\Domain\Transfer\Package;

use CartShift\Domain\Transfer\RecordEnvelope;

defined('ABSPATH') || exit;

final readonly class TransferPackageReader
{
    private TransferManifest $validatedManifest;
    private string $canonicalPath;

    public function __construct(private string $path, private TransferPackageValidator $validator)
    {
        $this->validatedManifest = $validator->assertValid($path);
        $canonical = realpath($path);
        if ($canonical === false) {
            throw new \RuntimeException('Transfer package is not a real directory.');
        }
        $this->canonicalPath = $canonical;
    }

    public function manifest(): TransferManifest
    {
        return $this->validatedManifest;
    }

    /** @return \Generator<int, RecordEnvelope> */
    public function records(): \Generator
    {
        $recordsPath = $this->assertValidRecordsFile();
        $stream = fopen($recordsPath, 'rb');
        if (!is_resource($stream)) {
            throw new \RuntimeException('Transfer record stream cannot be opened.');
        }
        try {
            while (($line = fgets($stream)) !== false) {
                $data = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
                if (!is_array($data)) {
                    throw new \RuntimeException('Transfer record row is invalid.');
                }
                yield TransferPackageValidator::hydrateRecord($data);
            }
        } finally {
            fclose($stream);
        }
    }

    /** @return resource */
    public function openAsset(string $sha256): mixed
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $sha256) !== 1
            || !isset($this->validatedManifest->assetSha256[$sha256])) {
            throw new \InvalidArgumentException('Asset is not present in the validated manifest.');
        }

        $assetPath = $this->assertValidAssetFile($sha256);
        $stream = fopen($assetPath, 'rb');
        if (!is_resource($stream)) {
            throw new \RuntimeException('Validated asset cannot be opened.');
        }
        return $stream;
    }

    private function assertPackageRootUnchanged(): void
    {
        clearstatcache(true, $this->path);
        $canonical = realpath($this->path);
        if ($canonical === false || $canonical !== $this->canonicalPath || is_link($this->path) || !is_dir($this->path)) {
            throw new \RuntimeException('Transfer package is not a real directory.');
        }
        if (((fileperms($this->path) & 0777) & 0077) !== 0) {
            throw new \RuntimeException('Transfer package directory permissions are not private.');
        }
    }

    private function assertValidRecordsFile(): string
    {
        $this->assertPackageRootUnchanged();
        $recordsPath = $this->path . '/records.ndjson';
        clearstatcache(true, $recordsPath);
        if (is_link($recordsPath) || !is_file($recordsPath)) {
            throw new \RuntimeException('Transfer package contains an invalid file.');
        }
        $resolved = realpath($recordsPath);
        if ($resolved === false || $resolved !== $this->canonicalPath . DIRECTORY_SEPARATOR . 'records.ndjson') {
            throw new \RuntimeException('Transfer package contains an invalid file.');
        }
        if (((fileperms($recordsPath) & 0777) & 0077) !== 0) {
            throw new \RuntimeException('Transfer package file permissions are not private.');
        }
        $actualHash = hash_file('sha256', $recordsPath);
        if (filesize($recordsPath) !== $this->validatedManifest->recordsBytes
            || !is_string($actualHash)
            || !hash_equals($this->validatedManifest->recordsSha256, $actualHash)) {
            throw new \RuntimeException('Transfer record stream hash or byte count differs from its manifest.');
        }
        return $recordsPath;
    }

    private function assertValidAssetFile(string $sha256): string
    {
        $this->assertPackageRootUnchanged();
        $assetsDir = $this->path . '/assets';
        clearstatcache(true, $assetsDir);
        $assetsRoot = realpath($assetsDir);
        if ($assetsRoot === false
            || $assetsRoot !== $this->canonicalPath . DIRECTORY_SEPARATOR . 'assets'
            || is_link($assetsDir)
            || !is_dir($assetsDir)) {
            throw new \RuntimeException('Transfer package contains an unexpected path.');
        }
        if (((fileperms($assetsDir) & 0777) & 0077) !== 0) {
            throw new \RuntimeException('Transfer asset directory permissions are not private.');
        }
        $assetPath = $assetsDir . '/' . $sha256;
        clearstatcache(true, $assetPath);
        if (is_link($assetPath) || !is_file($assetPath)) {
            throw new \RuntimeException('Transfer package contains an invalid asset path.');
        }
        $resolved = realpath($assetPath);
        if ($resolved === false || $resolved !== $assetsRoot . DIRECTORY_SEPARATOR . $sha256) {
            throw new \RuntimeException('Transfer package contains an invalid asset path.');
        }
        if (((fileperms($assetPath) & 0777) & 0077) !== 0) {
            throw new \RuntimeException('Transfer asset permissions are not private.');
        }
        $actualHash = hash_file('sha256', $assetPath);
        if (!is_string($actualHash) || !hash_equals($this->validatedManifest->assetSha256[$sha256], $actualHash)) {
            throw new \RuntimeException('Transfer asset differs from its content address.');
        }
        return $assetPath;
    }
}
