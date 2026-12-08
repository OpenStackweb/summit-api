<?php namespace App\Services\FileSystem\UploadIntegrity;
/**
 * Copyright 2026 OpenStack Foundation
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 * http://www.apache.org/licenses/LICENSE-2.0
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 **/
use Aws\S3\S3ClientInterface;
use Throwable;

/**
 * Class S3UploadFileReader
 * Every call carries its own time limits and is made once: the client has no
 * timeout of its own and retries a failed call by default.
 * @package App\Services\FileSystem\UploadIntegrity
 */
final class S3UploadFileReader implements IUploadFileReader
{
    public function __construct(
        private readonly S3ClientInterface $client,
        private readonly string $bucket,
        private readonly string $key,
        private readonly int $size,
        private readonly int $rangeConnectTimeout,
        private readonly int $rangeTimeout,
        private readonly int $downloadConnectTimeout,
        private readonly int $downloadTimeout,
    ) {
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function read(int $start, int $end): string
    {
        if ($start < 0 || $end < $start || $end >= $this->size) {
            throw new UploadIntegrityCheckFailed(sprintf("range %d-%d is outside a file of %d bytes", $start, $end, $this->size));
        }
        try {
            $result = $this->client->getObject([
                'Bucket' => $this->bucket,
                'Key' => $this->key,
                'Range' => sprintf('bytes=%d-%d', $start, $end),
                '@http' => ['connect_timeout' => $this->rangeConnectTimeout, 'timeout' => $this->rangeTimeout],
                '@retries' => 0,
            ]);
            $data = (string)$result['Body'];
        } catch (Throwable $ex) {
            throw new UploadIntegrityCheckFailed(sprintf("ranged read failed: %s", $ex->getMessage()), 0, $ex);
        }
        $length = $end - $start + 1;
        if (strlen($data) !== $length) {
            throw new UploadIntegrityCheckFailed(sprintf("storage returned %d of %d bytes at offset %d", strlen($data), $length, $start));
        }
        return $data;
    }

    public function withLocalCopy(callable $fn): mixed
    {
        $copy = $this->createCopyFile();
        try {
            try {
                $this->client->getObject([
                    'Bucket' => $this->bucket,
                    'Key' => $this->key,
                    'SaveAs' => $copy,
                    '@http' => ['connect_timeout' => $this->downloadConnectTimeout, 'timeout' => $this->downloadTimeout],
                    '@retries' => 0,
                ]);
                clearstatcache(true, $copy);
                $downloaded = filesize($copy);
            } catch (Throwable $ex) {
                throw new UploadIntegrityCheckFailed(sprintf("download failed: %s", $ex->getMessage()), 0, $ex);
            }
            if ($downloaded !== $this->size) {
                throw new UploadIntegrityCheckFailed(sprintf("downloaded %d of %d bytes", (int)$downloaded, $this->size));
            }
            return $fn($copy);
        } finally {
            @unlink($copy);
        }
    }

    /**
     * Creates the empty file of the local copy under a name no other user of the temp
     * directory can know first. The name keeps the extension of the stored file: a qpdf
     * that AppArmor confines opens only *.pdf paths.
     * @return string
     * @throws UploadIntegrityCheckFailed
     */
    private function createCopyFile(): string
    {
        $extension = preg_match('/\.[A-Za-z0-9]{1,10}$/', $this->key, $match) ? $match[0] : '';
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $path = sprintf('%s/upload_integrity_%s%s', sys_get_temp_dir(), bin2hex(random_bytes(8)), $extension);
            // x: fails when the name exists, and does not follow a link
            $handle = @fopen($path, 'x');
            if ($handle !== false) {
                fclose($handle);
                // private before the download writes to it
                if (!@chmod($path, 0600)) {
                    @unlink($path);
                    break;
                }
                return $path;
            }
        }
        throw new UploadIntegrityCheckFailed("could not create a temp file");
    }
}
