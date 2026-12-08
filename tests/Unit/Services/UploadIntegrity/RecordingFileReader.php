<?php namespace Tests\Unit\Services\UploadIntegrity;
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

use App\Services\FileSystem\UploadIntegrity\IUploadFileReader;
use App\Services\FileSystem\UploadIntegrity\UploadIntegrityCheckFailed;

/**
 * Class RecordingFileReader
 * An in-memory reader that records every range asked for.
 * @package Tests\Unit\Services\UploadIntegrity
 */
final class RecordingFileReader implements IUploadFileReader
{
    /** @var array<int, array{0: int, 1: int}> */
    public array $ranges = [];

    public int $localCopies = 0;

    /**
     * @param string $content
     * @param int|null $failOnRead 1-based number of the read that fails, null for none
     * @param string|null $localCopyPath a path to hand out as the local copy, null to write a real copy
     */
    public function __construct(
        private readonly string $content,
        private readonly ?int $failOnRead = null,
        private readonly ?string $localCopyPath = null,
    ) {
    }

    public function getSize(): int
    {
        return strlen($this->content);
    }

    public function read(int $start, int $end): string
    {
        $this->ranges[] = [$start, $end];
        if (count($this->ranges) === $this->failOnRead) {
            throw new UploadIntegrityCheckFailed("read failed");
        }
        if ($start < 0 || $end < $start || $end >= strlen($this->content)) {
            throw new UploadIntegrityCheckFailed("range outside the file");
        }
        return substr($this->content, $start, $end - $start + 1);
    }

    public function withLocalCopy(callable $fn): mixed
    {
        $this->localCopies++;
        if (!is_null($this->localCopyPath)) {
            return $fn($this->localCopyPath);
        }
        // .pdf: Ubuntu's AppArmor profile for qpdf refuses a temp path with no such extension
        $copy = sys_get_temp_dir() . '/recording_reader_' . bin2hex(random_bytes(6)) . '.pdf';
        file_put_contents($copy, $this->content);
        try {
            return $fn($copy);
        } finally {
            unlink($copy);
        }
    }

    public function bytesRead(): int
    {
        return array_sum(array_map(fn(array $range): int => $range[1] - $range[0] + 1, $this->ranges));
    }
}
