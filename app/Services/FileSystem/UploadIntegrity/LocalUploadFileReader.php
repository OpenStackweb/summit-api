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
use Throwable;

/**
 * Class LocalUploadFileReader
 * @package App\Services\FileSystem\UploadIntegrity
 */
final class LocalUploadFileReader implements IUploadFileReader
{
    public function __construct(private readonly string $path, private readonly int $size)
    {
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
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            throw new UploadIntegrityCheckFailed("could not open the local file");
        }
        $length = $end - $start + 1;
        $data = '';
        try {
            if (fseek($handle, $start) === 0) {
                while (strlen($data) < $length) {
                    $chunk = fread($handle, $length - strlen($data));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $data .= $chunk;
                }
            }
        } catch (Throwable $ex) {
            // the app turns a PHP warning into an ErrorException
            throw new UploadIntegrityCheckFailed(sprintf("local read failed: %s", $ex->getMessage()), 0, $ex);
        } finally {
            @fclose($handle);
        }
        if (strlen($data) !== $length) {
            throw new UploadIntegrityCheckFailed(sprintf("read %d of %d bytes at offset %d", strlen($data), $length, $start));
        }
        return $data;
    }

    public function withLocalCopy(callable $fn): mixed
    {
        // the request's own file: never deleted here
        return $fn($this->path);
    }
}
