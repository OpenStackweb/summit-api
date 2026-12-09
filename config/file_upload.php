<?php
/**
 * Copyright 2018 OpenStack Foundation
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

return [
    'max_file_upload_size' => env('FILE_UPLOAD_MAX_SIZE', 10485760),
    'storage_driver' => env('FILE_UPLOAD_STORAGE_DRIVER', 'local'),
    // Checks .pptx and .pdf media uploads when they arrive.
    'integrity_check' => [
        // off: no check. log: check, log the verdict, accept the file. enforce: reject a bad file.
        'mode' => env('FILE_UPLOAD_INTEGRITY_CHECK_MODE', 'off'),
        'qpdf_path' => env('FILE_UPLOAD_INTEGRITY_CHECK_QPDF_PATH', '/usr/bin/qpdf'),
        // in bytes; a larger .pdf is accepted without a check
        'pdf_max_size' => env('FILE_UPLOAD_INTEGRITY_CHECK_PDF_MAX_SIZE', 104857600),
        // time limits in seconds
        'range_connect_timeout' => env('FILE_UPLOAD_INTEGRITY_CHECK_RANGE_CONNECT_TIMEOUT', 2),
        'range_timeout' => env('FILE_UPLOAD_INTEGRITY_CHECK_RANGE_TIMEOUT', 5),
        'download_connect_timeout' => env('FILE_UPLOAD_INTEGRITY_CHECK_DOWNLOAD_CONNECT_TIMEOUT', 2),
        'download_timeout' => env('FILE_UPLOAD_INTEGRITY_CHECK_DOWNLOAD_TIMEOUT', 20),
        'qpdf_timeout' => env('FILE_UPLOAD_INTEGRITY_CHECK_QPDF_TIMEOUT', 5),
    ],
];