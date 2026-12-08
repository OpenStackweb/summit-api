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
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Class UploadIntegritySettings
 * @package App\Services\FileSystem\UploadIntegrity
 */
final class UploadIntegritySettings
{
    /**
     * Reads a size or a time limit. A value from the environment is text, and 0 or empty
     * text would mean "no limit" to the HTTP client and to the process runner.
     * @param string $name key under file_upload.integrity_check
     * @param int $default used when the value is not a whole number above 0
     */
    public static function positiveInt(string $name, int $default): int
    {
        $value = Config::get(sprintf("file_upload.integrity_check.%s", $name));
        if (is_null($value)) {
            return $default;
        }
        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int)trim($value);
        }
        if (is_int($value) && $value > 0) {
            return $value;
        }
        Log::warning(sprintf("UploadIntegritySettings::positiveInt %s is not a whole number above 0, using %d", $name, $default));
        return $default;
    }
}
