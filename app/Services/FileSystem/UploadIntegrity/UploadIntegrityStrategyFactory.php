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

/**
 * Class UploadIntegrityStrategyFactory
 * @package App\Services\FileSystem\UploadIntegrity
 */
final class UploadIntegrityStrategyFactory
{
    /**
     * @param string|null $extension
     * @return IUploadIntegrityStrategy|null null when files of this type are not checked
     */
    public static function build(?string $extension): ?IUploadIntegrityStrategy
    {
        switch (strtolower(trim((string)$extension))) {
            case 'pptx':
                return new PptxIntegrityStrategy();
            case 'pdf':
                return new PdfIntegrityStrategy(
                    (string)Config::get('file_upload.integrity_check.qpdf_path', '/usr/bin/qpdf'),
                    (int)Config::get('file_upload.integrity_check.pdf_max_size', 104857600),
                    (int)Config::get('file_upload.integrity_check.qpdf_timeout', 5)
                );
        }
        return null;
    }
}
