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
 * Interface IUploadIntegrityStrategy
 * The integrity rules for one file format.
 * @package App\Services\FileSystem\UploadIntegrity
 */
interface IUploadIntegrityStrategy
{
    /**
     * @param IUploadFileReader $reader
     * @return string|null why the file is rejected, or null when it passes
     * @throws UploadIntegrityCheckFailed when the check could not finish
     */
    public function check(IUploadFileReader $reader): ?string;
}
