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
use App\Http\Utils\FileSizeUtil;
use App\Http\Utils\FileUploadInfo;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\WhitespacePathNormalizer;
use models\exceptions\ValidationException;
use Throwable;

/**
 * Class UploadIntegrityValidator
 * @package App\Services\FileSystem\UploadIntegrity
 */
final class UploadIntegrityValidator implements IUploadIntegrityValidator
{
    const ModeOff = 'off';
    const ModeLog = 'log';
    const ModeEnforce = 'enforce';

    /**
     * @inheritDoc
     */
    public function validate(FileUploadInfo $fileInfo, string $context): void
    {
        $mode = self::ModeOff;
        $fileName = $fileInfo->getFileName();
        $started = microtime(true);

        // Only a verdict in enforce mode can fail the upload. Anything else that goes
        // wrong here says nothing about the file: accept it.
        try {
            $mode = self::mode();
            if ($mode === self::ModeOff) {
                return;
            }

            $strategy = UploadIntegrityStrategyFactory::build($fileInfo->getFileExt());
            if (is_null($strategy)) {
                return;
            }

            $reason = $strategy->check($this->buildReader($fileInfo));

            if (is_null($reason)) {
                Log::info(sprintf("UploadIntegrityValidator::validate %s file %s passed in %d ms", $context, $fileName, self::elapsed($started)));
                return;
            }

            Log::warning
            (
                sprintf
                (
                    "UploadIntegrityValidator::validate %s file %s is %s (mode %s, %d ms)",
                    $context,
                    $fileName,
                    $reason,
                    $mode,
                    self::elapsed($started)
                )
            );
        } catch (Throwable $ex) {
            Log::warning
            (
                sprintf
                (
                    "UploadIntegrityValidator::validate %s file %s check could not finish after %d ms, file accepted: %s",
                    $context,
                    $fileName,
                    self::elapsed($started),
                    $ex->getMessage()
                )
            );
            return;
        }

        if ($mode === self::ModeEnforce) {
            throw new ValidationException(sprintf("File %s is %s.", $fileName, $reason));
        }
    }

    /**
     * @return string off, log or enforce; a value that is none of these acts as off
     */
    private static function mode(): string
    {
        $value = Config::get('file_upload.integrity_check.mode', self::ModeOff);
        if (is_null($value) || $value === false || $value === '') {
            return self::ModeOff;
        }
        $mode = is_string($value) ? strtolower(trim($value)) : null;
        if ($mode === self::ModeOff || $mode === self::ModeLog || $mode === self::ModeEnforce) {
            return $mode;
        }
        Log::warning
        (
            sprintf
            (
                "UploadIntegrityValidator::mode unknown mode %s, the check is off",
                is_scalar($value) ? (string)$value : gettype($value)
            )
        );
        return self::ModeOff;
    }

    /**
     * @throws UploadIntegrityCheckFailed when no reader fits where the upload is
     */
    private function buildReader(FileUploadInfo $fileInfo): IUploadFileReader
    {
        $size = (int)$fileInfo->getSize(FileSizeUtil::B);

        if (!is_null($fileInfo->getFile())) {
            // multipart upload: the file is a local temp file of this request
            return new LocalUploadFileReader($fileInfo->getFilePath(), $size);
        }

        // The payload names a file on the upload disk. The disk normalizes that name
        // (slashes, "." and ".." parts) before it uses it, so do the same.
        $key = (new WhitespacePathNormalizer())->normalizePath((string)$fileInfo->getFilePath());
        $diskName = FileUploadInfo::getStorageDriver();
        $disk = Config::get(sprintf("filesystems.disks.%s", $diskName));
        $driver = $disk['driver'] ?? null;

        if ($driver === 'local') {
            return new LocalUploadFileReader(Storage::disk($diskName)->path($key), $size);
        }

        if ($driver === 's3') {
            if (!empty($disk['root']) || !empty($disk['prefix'])) {
                // the storage key is then not the object key
                throw new UploadIntegrityCheckFailed(sprintf("disk %s has a path prefix", $diskName));
            }
            if (empty($disk['bucket'])) {
                throw new UploadIntegrityCheckFailed(sprintf("disk %s has no bucket", $diskName));
            }
            return new S3UploadFileReader
            (
                Storage::disk($diskName)->getClient(),
                $disk['bucket'],
                $key,
                $size,
                UploadIntegritySettings::positiveInt('range_connect_timeout', 2),
                UploadIntegritySettings::positiveInt('range_timeout', 5),
                UploadIntegritySettings::positiveInt('download_connect_timeout', 2),
                UploadIntegritySettings::positiveInt('download_timeout', 20)
            );
        }

        throw new UploadIntegrityCheckFailed(sprintf("no reader for disk %s (driver %s)", $diskName, $driver ?? 'none'));
    }

    private static function elapsed(float $started): int
    {
        return (int)round((microtime(true) - $started) * 1000);
    }
}
