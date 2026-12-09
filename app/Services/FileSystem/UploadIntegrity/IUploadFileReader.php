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

/**
 * Interface IUploadFileReader
 * Reads an uploaded file where it is stored, without a full download.
 * @package App\Services\FileSystem\UploadIntegrity
 */
interface IUploadFileReader
{
    /**
     * @return int size in bytes
     */
    public function getSize(): int;

    /**
     * @param int $start absolute offset of the first byte
     * @param int $end absolute offset of the last byte, inclusive
     * @return string exactly $end - $start + 1 bytes
     * @throws UploadIntegrityCheckFailed
     */
    public function read(int $start, int $end): string;

    /**
     * Calls $fn with the path of a complete local copy of the file.
     * @param callable $fn function(string $localPath): mixed
     * @return mixed what $fn returns
     * @throws UploadIntegrityCheckFailed
     */
    public function withLocalCopy(callable $fn): mixed;
}
