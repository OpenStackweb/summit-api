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
use App\Http\Utils\FileUploadInfo;
use models\exceptions\ValidationException;

/**
 * Interface IUploadIntegrityValidator
 * @package App\Services\FileSystem\UploadIntegrity
 */
interface IUploadIntegrityValidator
{
    /**
     * Checks an upload that already passed the extension check.
     * @param FileUploadInfo $fileInfo
     * @param string $context names the upload in the log
     * @throws ValidationException in enforce mode, when the file is rejected
     */
    public function validate(FileUploadInfo $fileInfo, string $context): void;
}
