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

use App\Services\FileSystem\UploadIntegrity\LocalUploadFileReader;
use App\Services\FileSystem\UploadIntegrity\PdfIntegrityStrategy;
use App\Services\FileSystem\UploadIntegrity\UploadIntegrityCheckFailed;
use PHPUnit\Framework\TestCase;

/**
 * Class PdfIntegrityStrategyTest
 * The fixtures with a real verdict run the installed qpdf. The truncated fixtures never
 * reach it: what qpdf answers for a truncated file depends on its version.
 * pikepdf 10.18.4 wrote the fixtures. plain.pdf has 3 pages. locked.pdf has the user password
 * "fixture-user" and the owner password "fixture-owner" (AES-256). owner-only.pdf has that
 * owner password and no user password. truncated-classic.pdf is the first half of plain.pdf.
 * truncated-linearized.pdf is the first half of a 40-page linearized file.
 * @package Tests\Unit\Services\UploadIntegrity
 */
class PdfIntegrityStrategyTest extends TestCase
{
    private const QPDF = '/usr/bin/qpdf';

    private const MAX_SIZE = 104857600;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/uic_pdf_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
        parent::tearDown();
    }

    private static function fixture(string $name): string
    {
        return file_get_contents(__DIR__ . '/fixtures/' . $name);
    }

    private static function check(string $content, ?RecordingFileReader &$reader = null, string $qpdf = self::QPDF, int $timeout = 5): ?string
    {
        $reader = new RecordingFileReader($content);
        return (new PdfIntegrityStrategy($qpdf, self::MAX_SIZE, $timeout))->check($reader);
    }

    /**
     * A stand-in for qpdf: a shell script that gets the same arguments.
     */
    private function fakeQpdf(string $body): string
    {
        $path = $this->dir . '/fake-qpdf';
        file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0700);
        return $path;
    }

    private function assertCheckFails(string $qpdf, int $timeout = 5): void
    {
        try {
            self::check(self::fixture('plain.pdf'), $reader, $qpdf, $timeout);
            $this->fail('the check must not give a verdict');
        } catch (UploadIntegrityCheckFailed) {
            $this->assertSame(1, $reader->localCopies);
        }
    }

    public function testAPlainPdfPassesFromItsTailAndOneLocalCopy(): void
    {
        $plain = self::fixture('plain.pdf');
        $size = strlen($plain);

        $this->assertNull(self::check($plain, $reader));
        $this->assertSame([[$size - 1024, $size - 1]], $reader->ranges);
        $this->assertSame(1, $reader->localCopies);
    }

    public function testAPdfThatNeedsAPasswordToOpenIsRejected(): void
    {
        $this->assertSame(PdfIntegrityStrategy::ReasonPasswordProtected, self::check(self::fixture('locked.pdf')));
    }

    public function testAPdfWithAnOwnerPasswordOnlyPasses(): void
    {
        $this->assertNull(self::check(self::fixture('owner-only.pdf')));
    }

    public function testAPdfThatQpdfCannotOpenIsACheckFailureAndNotAReject(): void
    {
        $reader = new RecordingFileReader(self::fixture('plain.pdf'), localCopyPath: $this->dir . '/gone.pdf');

        $this->expectException(UploadIntegrityCheckFailed::class);
        $this->expectExceptionMessage('qpdf could not open the file');
        (new PdfIntegrityStrategy(self::QPDF, self::MAX_SIZE, 5))->check($reader);
    }

    public function testACompleteFileThatIsNotAPdfIsRejectedAsCorrupt(): void
    {
        $garbage = "%PDF-1.7\n" . str_repeat("garbage\n", 50) . "%%EOF\n";

        $this->assertSame(PdfIntegrityStrategy::ReasonCorrupt, self::check($garbage));
    }

    public function testATruncatedClassicPdfIsRejectedBeforeQpdfRuns(): void
    {
        $this->assertSame(PdfIntegrityStrategy::ReasonIncomplete, self::check(self::fixture('truncated-classic.pdf'), $reader));
        $this->assertSame(0, $reader->localCopies);
    }

    public function testATruncatedLinearizedPdfIsRejectedBeforeQpdfRuns(): void
    {
        $this->assertSame(PdfIntegrityStrategy::ReasonIncomplete, self::check(self::fixture('truncated-linearized.pdf'), $reader));
        $this->assertSame(0, $reader->localCopies);
    }

    public function testAnEmptyFileIsRejectedWithoutARead(): void
    {
        $this->assertSame(PdfIntegrityStrategy::ReasonIncomplete, self::check('', $reader));
        $this->assertSame([], $reader->ranges);
        $this->assertSame(0, $reader->localCopies);
    }

    public function testAPdfOverTheSizeLimitIsACheckFailureWithoutARead(): void
    {
        $reader = new RecordingFileReader(self::fixture('plain.pdf'));

        try {
            (new PdfIntegrityStrategy(self::QPDF, 1000, 5))->check($reader);
            $this->fail('a file over the limit must not be checked');
        } catch (UploadIntegrityCheckFailed) {
            $this->assertSame([], $reader->ranges);
            $this->assertSame(0, $reader->localCopies);
        }
    }

    public function testAPdfExactlyAtTheSizeLimitIsChecked(): void
    {
        $plain = self::fixture('plain.pdf');
        $reader = new RecordingFileReader($plain);

        $this->assertNull((new PdfIntegrityStrategy(self::QPDF, strlen($plain), 5))->check($reader));
        $this->assertSame(1, $reader->localCopies);
    }

    public function testQpdfGetsThePathAsOneArgumentThatNoShellReads(): void
    {
        $plain = self::fixture('plain.pdf');
        $path = $this->dir . "/a b; $(echo x) 'q'.pdf";
        file_put_contents($path, $plain);
        $log = $this->dir . '/calls.log';
        $qpdf = $this->fakeQpdf("printf '%s|%s|%s\\n' \"$#\" \"$1\" \"$2\" >> " . escapeshellarg($log) . "\n" . 'exit 2');

        $verdict = (new PdfIntegrityStrategy($qpdf, self::MAX_SIZE, 5))->check(new LocalUploadFileReader($path, strlen($plain)));

        $this->assertSame(PdfIntegrityStrategy::ReasonCorrupt, $verdict);
        $this->assertSame(['2|--requires-password|' . $path, '2|--check|' . $path], file($log, FILE_IGNORE_NEW_LINES));
    }

    public function testWarningsFromQpdfPass(): void
    {
        // 3 is "encrypted, opens without a password" for the first command and "warnings" for the second
        $this->assertNull(self::check(self::fixture('plain.pdf'), $reader, $this->fakeQpdf('exit 3')));
    }

    public function testAnUnexpectedExitCodeFromTheFirstCommandIsACheckFailure(): void
    {
        $this->assertCheckFails($this->fakeQpdf('[ "$1" = "--requires-password" ] && exit 1' . "\n" . 'exit 0'));
    }

    public function testAnUnexpectedExitCodeFromTheSecondCommandIsACheckFailure(): void
    {
        $this->assertCheckFails($this->fakeQpdf('[ "$1" = "--check" ] && exit 1' . "\n" . 'exit 2'));
    }

    public function testAMissingQpdfIsACheckFailure(): void
    {
        $this->assertCheckFails($this->dir . '/no-such-qpdf');
    }

    public function testAQpdfKilledByASignalIsACheckFailure(): void
    {
        $this->assertCheckFails($this->fakeQpdf('kill -KILL $$'));
    }

    public function testAQpdfThatRunsPastItsTimeLimitIsACheckFailure(): void
    {
        $started = microtime(true);

        $this->assertCheckFails($this->fakeQpdf('exec sleep 30'), 1);
        $this->assertLessThan(10, microtime(true) - $started);
    }

    public function testAFailedTailReadIsACheckFailureAndNotAReject(): void
    {
        $reader = new RecordingFileReader(self::fixture('plain.pdf'), failOnRead: 1);

        $this->expectException(UploadIntegrityCheckFailed::class);
        (new PdfIntegrityStrategy(self::QPDF, self::MAX_SIZE, 5))->check($reader);
    }
}
