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
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Class PdfIntegrityStrategy
 * Checks a .pdf with qpdf on a complete local copy.
 * @package App\Services\FileSystem\UploadIntegrity
 */
final class PdfIntegrityStrategy implements IUploadIntegrityStrategy
{
    const ReasonIncomplete = 'an incomplete .pdf file';
    const ReasonPasswordProtected = 'password-protected';
    const ReasonCorrupt = 'a corrupt .pdf file';

    private const EndOfFileMarker = '%%EOF';
    private const EndOfFileWindow = 1024;
    private const ErrorOutputLimit = 4096;

    /**
     * @param string $qpdfPath absolute path of the qpdf binary
     * @param int $maxSize in bytes; a larger file is not checked
     * @param int $processTimeout in seconds, for each qpdf command
     */
    public function __construct(
        private readonly string $qpdfPath,
        private readonly int $maxSize,
        private readonly int $processTimeout,
    ) {
    }

    public function check(IUploadFileReader $reader): ?string
    {
        $size = $reader->getSize();
        if ($size > $this->maxSize) {
            throw new UploadIntegrityCheckFailed(sprintf("a PDF of %d bytes is over the limit of %d bytes", $size, $this->maxSize));
        }
        if ($size < 1) {
            return self::ReasonIncomplete;
        }
        // qpdf repairs some truncated files and reports warnings only, and which files it
        // repairs depends on its version. The end-of-file marker decides those files.
        $tail = $reader->read(max(0, $size - self::EndOfFileWindow), $size - 1);
        if (!str_contains($tail, self::EndOfFileMarker)) {
            return self::ReasonIncomplete;
        }

        return $reader->withLocalCopy(function (string $path): ?string {
            // 0: a password is needed to open. 2: not encrypted. 3: encrypted, opens without a password.
            $requiresPassword = $this->qpdf('--requires-password', $path);
            if ($requiresPassword === 0) {
                return self::ReasonPasswordProtected;
            }
            if ($requiresPassword !== 2 && $requiresPassword !== 3) {
                throw new UploadIntegrityCheckFailed(sprintf("qpdf --requires-password exited with %d", $requiresPassword));
            }
            // 0: no problems. 2: errors. 3: warnings only, which valid Keynote exports carry.
            $check = $this->qpdf('--check', $path);
            if ($check === 2) {
                return self::ReasonCorrupt;
            }
            if ($check !== 0 && $check !== 3) {
                throw new UploadIntegrityCheckFailed(sprintf("qpdf --check exited with %d", $check));
            }
            return null;
        });
    }

    /**
     * @return int the exit code
     * @throws UploadIntegrityCheckFailed on a timeout, a signal, a process that did not start or a file qpdf could not open
     */
    private function qpdf(string $option, string $path): int
    {
        $errors = '';
        try {
            // an argument array: no shell reads the path
            $process = new Process([$this->qpdfPath, $option, $path]);
            $process->setTimeout($this->processTimeout);
            // nothing is buffered: the callback keeps the start of the error output only
            $process->disableOutput();
            $exitCode = $process->run(function (string $type, string $data) use (&$errors): void {
                if ($type === Process::ERR && strlen($errors) < self::ErrorOutputLimit) {
                    $errors .= substr($data, 0, self::ErrorOutputLimit - strlen($errors));
                }
            });
        } catch (Throwable $ex) {
            throw new UploadIntegrityCheckFailed(sprintf("qpdf %s did not finish: %s", $option, $ex->getMessage()), 0, $ex);
        }
        // qpdf also exits with 2 when it cannot open the file (file permissions, a qpdf that
        // AppArmor confines to *.pdf paths). That exit code says nothing about the file.
        if ($exitCode === 2 && str_contains($errors, sprintf('open %s:', $path))) {
            throw new UploadIntegrityCheckFailed(sprintf("qpdf could not open the file: %s", trim(explode("\n", $errors, 2)[0])));
        }
        return $exitCode;
    }
}
