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

use App\Http\Utils\FileUploadInfo;
use App\Services\FileSystem\UploadIntegrity\IUploadIntegrityValidator;
use App\Services\FileSystem\UploadIntegrity\PdfIntegrityStrategy;
use App\Services\FileSystem\UploadIntegrity\PptxIntegrityStrategy;
use App\Services\FileSystem\UploadIntegrity\UploadIntegrityStrategyFactory;
use Aws\Handler\Guzzle\GuzzleHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use models\exceptions\ValidationException;
use Tests\TestCase;

/**
 * Class UploadIntegrityValidatorTest
 * @package Tests\Unit\Services\UploadIntegrity
 */
class UploadIntegrityValidatorTest extends TestCase
{
    private const CONTEXT = 'presentation 7 media upload type 3';

    private const LOCKED_DECK_MESSAGE = 'File deck.pptx is protected (password or rights management) or not a valid .pptx file.';

    private string $dir;

    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/uic_validator_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        Storage::fake('local');
        Config::set('file_upload.storage_driver', 'local');
        Config::set('file_upload.integrity_check.mode', 'enforce');
        Config::set('file_upload.integrity_check.qpdf_path', '/usr/bin/qpdf');
        Log::spy();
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

    private function validator(): IUploadIntegrityValidator
    {
        return App::make(IUploadIntegrityValidator::class);
    }

    /**
     * A chunked upload: the file is already on the upload disk and the payload names it.
     */
    private function stagedUpload(string $content, string $filename): FileUploadInfo
    {
        $key = 'upload/abc/' . $filename;
        Storage::disk('local')->put($key, $content);
        return FileUploadInfo::buildFromPayload(['filepath' => $key, 'filename' => $filename]);
    }

    private function multipartUpload(string $content, string $filename): FileUploadInfo
    {
        $path = $this->dir . '/php-upload.pdf';
        file_put_contents($path, $content);
        $request = LaravelRequest::create('/', 'POST', [], [], ['file' => new UploadedFile($path, $filename, null, null, true)]);
        return FileUploadInfo::build($request, []);
    }

    /**
     * Puts an S3 disk on the upload disk name. The first two responses answer the
     * existence and size lookups of FileUploadInfo.
     */
    private function s3Upload(string $content, string $filename, array $responses, array $diskConfig = [], string $folder = 'upload/abc/'): FileUploadInfo
    {
        $head = new Response(200, ['Content-Length' => strlen($content), 'Last-Modified' => 'Mon, 07 Dec 2026 10:00:00 GMT']);
        $stack = HandlerStack::create(new MockHandler(array_merge([$head, $head], $responses)));
        $stack->push(Middleware::history($this->history));
        Config::set('filesystems.disks.file_api_disk', $diskConfig + [
            'driver' => 's3',
            'key' => 'key',
            'secret' => 'secret',
            'region' => 'us-east-1',
            'bucket' => 'uploads',
            'endpoint' => 'https://storage.test',
            'use_path_style_endpoint' => true,
            'http_handler' => new GuzzleHandler(new Client(['handler' => $stack])),
        ]);
        Config::set('file_upload.storage_driver', 'file_api_disk');
        Storage::forgetDisk('file_api_disk');
        return FileUploadInfo::buildFromPayload(['filepath' => $folder . $filename, 'filename' => $filename]);
    }

    /**
     * @return array<int, array<string, mixed>> the requests the validator made, after the two lookups
     */
    private function validatorRequests(): array
    {
        return array_slice($this->history, 2);
    }

    private function fakeQpdf(string $body): string
    {
        $path = $this->dir . '/fake-qpdf';
        file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0700);
        return $path;
    }

    private static function tempCopies(): array
    {
        return glob(sys_get_temp_dir() . '/upload_integrity_*');
    }

    private function assertLogged(string $level, string ...$fragments): void
    {
        Log::shouldHaveReceived($level)->withArgs(function (string $message) use ($fragments): bool {
            foreach ($fragments as $fragment) {
                if (!str_contains($message, $fragment)) {
                    return false;
                }
            }
            return true;
        })->once();
    }

    private function assertNoVerdictLogged(string $about = 'UploadIntegrityValidator'): void
    {
        $isVerdict = fn(string $message): bool => str_contains($message, $about);
        Log::shouldNotHaveReceived('info', [\Mockery::on($isVerdict)]);
        Log::shouldNotHaveReceived('warning', [\Mockery::on($isVerdict)]);
    }

    /**
     * The file is accepted, one warning names the upload, and no temp copy is left.
     */
    private function assertAcceptedUnchecked(FileUploadInfo $upload): void
    {
        $before = self::tempCopies();

        $this->validator()->validate($upload, self::CONTEXT);

        $this->assertLogged('warning', self::CONTEXT, $upload->getFileName(), 'could not finish');
        $this->assertSame($before, self::tempCopies());
    }

    public function testTheFactoryPicksAStrategyByExtensionWithoutRegardToCase(): void
    {
        $this->assertInstanceOf(PptxIntegrityStrategy::class, UploadIntegrityStrategyFactory::build('pptx'));
        $this->assertInstanceOf(PptxIntegrityStrategy::class, UploadIntegrityStrategyFactory::build('PPTX'));
        $this->assertInstanceOf(PdfIntegrityStrategy::class, UploadIntegrityStrategyFactory::build('pdf'));
        $this->assertInstanceOf(PdfIntegrityStrategy::class, UploadIntegrityStrategyFactory::build('Pdf'));
        $this->assertNull(UploadIntegrityStrategyFactory::build('ppt'));
        $this->assertNull(UploadIntegrityStrategyFactory::build('png'));
        $this->assertNull(UploadIntegrityStrategyFactory::build(''));
        $this->assertNull(UploadIntegrityStrategyFactory::build(null));
    }

    public function testTheSettingIsOffUnlessTheEnvironmentSetsIt(): void
    {
        $name = 'FILE_UPLOAD_INTEGRITY_CHECK_MODE';
        $saved = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
        $mode = fn(): string => (require base_path('config/file_upload.php'))['integrity_check']['mode'];

        try {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
            $this->assertSame('off', $mode());

            $_SERVER[$name] = 'log';
            $this->assertSame('log', $mode());
        } finally {
            unset($_ENV[$name], $_SERVER[$name]);
            if (!is_null($saved[0])) {
                $_ENV[$name] = $saved[0];
            }
            if (!is_null($saved[1])) {
                $_SERVER[$name] = $saved[1];
            }
            if ($saved[2] !== false) {
                putenv($name . '=' . $saved[2]);
            }
        }
    }

    public function testOffAcceptsALockedDeckWithoutAReadAndLogsNoVerdict(): void
    {
        $upload = $this->s3Upload(self::fixture('locked.pptx'), 'deck.pptx', []);
        Config::set('file_upload.integrity_check.mode', 'off');

        $this->validator()->validate($upload, self::CONTEXT);

        $this->assertCount(0, $this->validatorRequests());
        $this->assertNoVerdictLogged();
    }

    public function testLogAcceptsALockedDeckAndLogsTheVerdict(): void
    {
        Config::set('file_upload.integrity_check.mode', 'log');

        $this->validator()->validate($this->stagedUpload(self::fixture('locked.pptx'), 'deck.pptx'), self::CONTEXT);

        $this->assertLogged('warning', self::CONTEXT, 'deck.pptx', PptxIntegrityStrategy::ReasonProtected);
    }

    public function testLogLogsAPassingVerdictToo(): void
    {
        Config::set('file_upload.integrity_check.mode', 'log');

        $this->validator()->validate($this->stagedUpload(self::fixture('plain.pptx'), 'deck.pptx'), self::CONTEXT);

        $this->assertLogged('info', self::CONTEXT, 'deck.pptx', 'passed');
    }

    public function testEnforceRejectsALockedDeckWithASpeakerMessage(): void
    {
        $upload = $this->stagedUpload(self::fixture('locked.pptx'), 'deck.pptx');

        try {
            $this->validator()->validate($upload, self::CONTEXT);
            $this->fail('a locked deck must be rejected');
        } catch (ValidationException $ex) {
            $this->assertSame(self::LOCKED_DECK_MESSAGE, $ex->getMessage());
            $this->assertLogged('warning', self::CONTEXT, 'deck.pptx', PptxIntegrityStrategy::ReasonProtected);
        }
    }

    public function testEnforceRejectsALockedPdfWithASpeakerMessage(): void
    {
        $upload = $this->stagedUpload(self::fixture('locked.pdf'), 'slides.pdf');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('File slides.pdf is password-protected.');
        $this->validator()->validate($upload, self::CONTEXT);
    }

    public function testEnforceAcceptsEveryPlainFixture(): void
    {
        $this->validator()->validate($this->stagedUpload(self::fixture('plain.pptx'), 'deck.pptx'), self::CONTEXT);
        $this->validator()->validate($this->stagedUpload(self::fixture('plain.pdf'), 'slides.pdf'), self::CONTEXT);
        $this->validator()->validate($this->stagedUpload(self::fixture('owner-only.pdf'), 'owner.pdf'), self::CONTEXT);

        Log::shouldHaveReceived('info')->withArgs(fn(string $message): bool => str_contains($message, 'passed'))->times(3);
    }

    public function testEnforceChecksAnUpperCaseExtension(): void
    {
        $upload = $this->stagedUpload(self::fixture('locked.pptx'), 'DECK.PPTX');

        $this->expectException(ValidationException::class);
        $this->validator()->validate($upload, self::CONTEXT);
    }

    public function testEnforceChecksAMultipartUploadAndKeepsTheRequestFile(): void
    {
        $upload = $this->multipartUpload(self::fixture('locked.pdf'), 'slides.pdf');

        try {
            $this->validator()->validate($upload, self::CONTEXT);
            $this->fail('a locked PDF must be rejected');
        } catch (ValidationException $ex) {
            $this->assertSame('File slides.pdf is password-protected.', $ex->getMessage());
            $this->assertFileExists($upload->getFilePath());
        }
    }

    public function testFilesOfOtherTypesAreNotChecked(): void
    {
        $locked = self::fixture('locked.pptx');

        $this->validator()->validate($this->stagedUpload($locked, 'deck.ppt'), self::CONTEXT);
        $this->validator()->validate($this->stagedUpload($locked, 'slide.png'), self::CONTEXT);
        $this->validator()->validate($this->stagedUpload($locked, 'deck'), self::CONTEXT);

        $this->assertNoVerdictLogged();
    }

    public function testAnUnknownModeActsAsOffWithAWarning(): void
    {
        Config::set('file_upload.integrity_check.mode', 'enforced');

        $this->validator()->validate($this->stagedUpload(self::fixture('locked.pptx'), 'deck.pptx'), self::CONTEXT);

        $this->assertLogged('warning', 'unknown mode', 'enforced');
        $this->assertNoVerdictLogged('deck.pptx');
    }

    public function testAModeThatIsNotTextActsAsOff(): void
    {
        Config::set('file_upload.integrity_check.mode', ['enforce']);

        $this->validator()->validate($this->stagedUpload(self::fixture('locked.pptx'), 'deck.pptx'), self::CONTEXT);

        $this->assertLogged('warning', 'unknown mode');
        $this->assertNoVerdictLogged('deck.pptx');
    }

    public function testASettingThatBreaksTheStrategyAcceptsTheFile(): void
    {
        Config::set('file_upload.integrity_check.qpdf_path', ['/usr/bin/qpdf']);

        $this->assertAcceptedUnchecked($this->stagedUpload(self::fixture('locked.pdf'), 'slides.pdf'));
    }

    public function testAZeroOrEmptyQpdfSettingFallsBackToItsDefault(): void
    {
        // 0 would mean "no time limit" to the process runner and "every file is too large" to the size limit
        Config::set('file_upload.integrity_check.qpdf_timeout', 0);
        Config::set('file_upload.integrity_check.pdf_max_size', '');
        $started = microtime(true);

        $this->validator()->validate($this->stagedUpload(self::fixture('plain.pdf'), 'plain.pdf'), self::CONTEXT);
        $this->assertLogged('info', 'plain.pdf', 'passed');

        Config::set('file_upload.integrity_check.qpdf_path', $this->fakeQpdf('exec sleep 30'));
        $this->validator()->validate($this->stagedUpload(self::fixture('locked.pdf'), 'slides.pdf'), self::CONTEXT);
        $this->assertLogged('warning', 'slides.pdf', 'could not finish');
        $this->assertLessThan(20, microtime(true) - $started);
    }

    public function testAMissingQpdfAcceptsTheFile(): void
    {
        Config::set('file_upload.integrity_check.qpdf_path', $this->dir . '/no-such-qpdf');

        $this->assertAcceptedUnchecked($this->stagedUpload(self::fixture('locked.pdf'), 'slides.pdf'));
    }

    public function testAnUnexpectedQpdfExitCodeAcceptsTheFile(): void
    {
        Config::set('file_upload.integrity_check.qpdf_path', $this->fakeQpdf('exit 7'));

        $this->assertAcceptedUnchecked($this->stagedUpload(self::fixture('locked.pdf'), 'slides.pdf'));
    }

    public function testAQpdfTimeoutAcceptsTheFile(): void
    {
        Config::set('file_upload.integrity_check.qpdf_path', $this->fakeQpdf('exec sleep 30'));
        Config::set('file_upload.integrity_check.qpdf_timeout', 1);

        $this->assertAcceptedUnchecked($this->stagedUpload(self::fixture('locked.pdf'), 'slides.pdf'));
    }

    public function testAPdfOverTheSizeLimitAcceptsTheFile(): void
    {
        Config::set('file_upload.integrity_check.pdf_max_size', 1000);

        $this->assertAcceptedUnchecked($this->stagedUpload(self::fixture('locked.pdf'), 'slides.pdf'));
    }

    public function testADiskDriverWithNoReaderAcceptsTheFile(): void
    {
        $upload = $this->stagedUpload(self::fixture('locked.pptx'), 'deck.pptx');
        Config::set('filesystems.disks.other_disk', ['driver' => 'ftp', 'host' => 'ftp.test']);
        Config::set('file_upload.storage_driver', 'other_disk');

        $this->assertAcceptedUnchecked($upload);
    }

    public function testEnforceReadsAnS3UploadByRangeWithTheConfiguredTimeLimits(): void
    {
        Config::set('file_upload.integrity_check.range_connect_timeout', 3);
        Config::set('file_upload.integrity_check.range_timeout', 7);
        $locked = self::fixture('locked.pptx');
        $upload = $this->s3Upload($locked, 'deck.pptx', [new Response(206, [], substr($locked, 0, 8))]);

        try {
            $this->validator()->validate($upload, self::CONTEXT);
            $this->fail('a locked deck must be rejected');
        } catch (ValidationException $ex) {
            $this->assertSame(self::LOCKED_DECK_MESSAGE, $ex->getMessage());
        }

        $requests = $this->validatorRequests();
        $this->assertCount(1, $requests);
        $this->assertSame('/uploads/upload/abc/deck.pptx', $requests[0]['request']->getUri()->getPath());
        $this->assertSame('bytes=0-7', $requests[0]['request']->getHeaderLine('Range'));
        $this->assertSame(3, $requests[0]['options']['connect_timeout']);
        $this->assertSame(7, $requests[0]['options']['timeout']);
    }

    public function testAZeroOrEmptyS3TimeLimitFallsBackToItsDefault(): void
    {
        // 0 means "no time limit" to the HTTP client
        Config::set('file_upload.integrity_check.range_connect_timeout', '');
        Config::set('file_upload.integrity_check.range_timeout', '0');
        $locked = self::fixture('locked.pptx');
        $upload = $this->s3Upload($locked, 'deck.pptx', [new Response(206, [], substr($locked, 0, 8))]);

        try {
            $this->validator()->validate($upload, self::CONTEXT);
            $this->fail('a locked deck must be rejected');
        } catch (ValidationException) {
            $options = $this->validatorRequests()[0]['options'];
            $this->assertSame(2, $options['connect_timeout']);
            $this->assertSame(5, $options['timeout']);
            $this->assertLogged('warning', 'range_timeout', 'using 5');
        }
    }

    public function testAZeroOrEmptyS3DownloadTimeLimitFallsBackToItsDefault(): void
    {
        Config::set('file_upload.integrity_check.download_connect_timeout', '');
        Config::set('file_upload.integrity_check.download_timeout', '0');
        $locked = self::fixture('locked.pdf');
        $upload = $this->s3Upload($locked, 'slides.pdf', [
            new Response(206, [], substr($locked, -1024)),
            new Response(200, [], $locked),
        ]);

        try {
            $this->validator()->validate($upload, self::CONTEXT);
            $this->fail('a locked PDF must be rejected');
        } catch (ValidationException) {
            $options = $this->validatorRequests()[1]['options'];
            $this->assertSame(2, $options['connect_timeout']);
            $this->assertSame(20, $options['timeout']);
        }
    }

    public function testAnEnforceVerdictIsNotLostWhenItsLogLineFails(): void
    {
        $upload = $this->stagedUpload(self::fixture('locked.pptx'), 'deck.pptx');
        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('the log is down'));

        // the reject must not turn into an accept
        $this->expectException(\RuntimeException::class);
        $this->validator()->validate($upload, self::CONTEXT);
    }

    public function testAnS3StorageKeyIsReadAsTheDiskReadsIt(): void
    {
        $locked = self::fixture('locked.pptx');
        $upload = $this->s3Upload($locked, 'deck.pptx', [new Response(206, [], substr($locked, 0, 8))], [], '/upload//abc/./');

        try {
            $this->validator()->validate($upload, self::CONTEXT);
            $this->fail('a locked deck must be rejected');
        } catch (ValidationException) {
            $paths = array_map(fn(array $entry): string => $entry['request']->getUri()->getPath(), $this->history);
            $this->assertSame(array_fill(0, 3, '/uploads/upload/abc/deck.pptx'), $paths);
        }
    }

    public function testEnforceDownloadsAnS3PdfWithTheConfiguredTimeLimitsAndRemovesTheCopy(): void
    {
        Config::set('file_upload.integrity_check.download_connect_timeout', 4);
        Config::set('file_upload.integrity_check.download_timeout', 9);
        $locked = self::fixture('locked.pdf');
        $before = self::tempCopies();
        $upload = $this->s3Upload($locked, 'slides.pdf', [
            new Response(206, [], substr($locked, -1024)),
            new Response(200, [], $locked),
        ]);

        try {
            $this->validator()->validate($upload, self::CONTEXT);
            $this->fail('a locked PDF must be rejected');
        } catch (ValidationException $ex) {
            $this->assertSame('File slides.pdf is password-protected.', $ex->getMessage());
        }

        $requests = $this->validatorRequests();
        $this->assertCount(2, $requests);
        $this->assertSame(sprintf('bytes=%d-%d', strlen($locked) - 1024, strlen($locked) - 1), $requests[0]['request']->getHeaderLine('Range'));
        $this->assertSame('', $requests[1]['request']->getHeaderLine('Range'));
        $this->assertSame(4, $requests[1]['options']['connect_timeout']);
        $this->assertSame(9, $requests[1]['options']['timeout']);
        $this->assertSame($before, self::tempCopies());
    }

    public function testAFailedRangedReadAcceptsTheFileAfterOneAttempt(): void
    {
        $locked = self::fixture('locked.pptx');
        $upload = $this->s3Upload($locked, 'deck.pptx', [new Response(500), new Response(206, [], substr($locked, 0, 8))]);

        $this->assertAcceptedUnchecked($upload);
        $this->assertCount(1, $this->validatorRequests());
    }

    public function testAnS3DiskWithAPathPrefixAcceptsTheFileWithoutARead(): void
    {
        $locked = self::fixture('locked.pptx');
        $upload = $this->s3Upload($locked, 'deck.pptx', [new Response(206, [], substr($locked, 0, 8))], ['root' => 'tenant-a']);

        $this->assertAcceptedUnchecked($upload);
        $this->assertCount(0, $this->validatorRequests());
    }
}
