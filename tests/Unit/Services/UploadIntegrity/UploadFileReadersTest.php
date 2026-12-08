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
use App\Services\FileSystem\UploadIntegrity\S3UploadFileReader;
use App\Services\FileSystem\UploadIntegrity\UploadIntegrityCheckFailed;
use Aws\Handler\Guzzle\GuzzleHandler;
use Aws\S3\S3Client;
use ErrorException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Class UploadFileReadersTest
 * @package Tests\Unit\Services\UploadIntegrity
 */
class UploadFileReadersTest extends TestCase
{
    private string $dir;

    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/uic_readers_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
        parent::tearDown();
    }

    private function localFile(string $content): string
    {
        $path = $this->dir . '/upload.bin';
        file_put_contents($path, $content);
        return $path;
    }

    private static function bytes(int $count): string
    {
        return implode('', array_map('chr', range(0, $count - 1)));
    }

    private function s3Reader(array $responses, int $size): S3UploadFileReader
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $client = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'endpoint' => 'https://storage.test',
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'http_handler' => new GuzzleHandler(new Client(['handler' => $stack])),
        ]);
        return new S3UploadFileReader(
            client: $client,
            bucket: 'uploads',
            key: 'upload/abc/deck.pptx',
            size: $size,
            rangeConnectTimeout: 2,
            rangeTimeout: 5,
            downloadConnectTimeout: 2,
            downloadTimeout: 20,
        );
    }

    public function testLocalReaderReturnsTheRangeAskedFor(): void
    {
        $content = self::bytes(256);
        $reader = new LocalUploadFileReader($this->localFile($content), 256);

        $this->assertSame(256, $reader->getSize());
        $this->assertSame(substr($content, 10, 10), $reader->read(10, 19));
        $this->assertSame(substr($content, 255, 1), $reader->read(255, 255));
    }

    public function testLocalReaderFailsOnARangePastTheStatedSize(): void
    {
        $reader = new LocalUploadFileReader($this->localFile(self::bytes(256)), 256);

        $this->expectException(UploadIntegrityCheckFailed::class);
        $reader->read(250, 256);
    }

    public function testLocalReaderFailsWhenTheFileHoldsFewerBytesThanItsStatedSize(): void
    {
        $reader = new LocalUploadFileReader($this->localFile(self::bytes(100)), 200);

        $this->expectException(UploadIntegrityCheckFailed::class);
        $reader->read(90, 109);
    }

    public function testLocalReaderFailsOnAMissingFile(): void
    {
        $reader = new LocalUploadFileReader($this->dir . '/missing.bin', 256);

        $this->expectException(UploadIntegrityCheckFailed::class);
        $reader->read(0, 7);
    }

    public function testLocalReaderFailsAsACheckFailureWhenPhpWarningsAreThrown(): void
    {
        // The app turns PHP warnings and notices into ErrorException (HandleExceptions).
        // A directory opens, then every read raises a notice.
        $reader = new LocalUploadFileReader($this->dir, 256);
        $reporting = error_reporting(E_ALL);
        set_error_handler(function (int $level, string $message, string $file, int $line): bool {
            if (error_reporting() & $level) {
                throw new ErrorException($message, 0, $level, $file, $line);
            }
            return false;
        });

        try {
            $reader->read(0, 7);
            $this->fail('a directory must not return bytes');
        } catch (UploadIntegrityCheckFailed $ex) {
            $this->assertInstanceOf(ErrorException::class, $ex->getPrevious());
        } finally {
            restore_error_handler();
            error_reporting($reporting);
        }
    }

    public function testLocalReaderPassesItsOwnFileAsTheLocalCopyAndKeepsIt(): void
    {
        $path = $this->localFile(self::bytes(16));
        $reader = new LocalUploadFileReader($path, 16);

        $seen = $reader->withLocalCopy(fn(string $copy): string => $copy);

        $this->assertSame($path, $seen);
        $this->assertFileExists($path);
    }

    public function testS3ReaderAsksForTheRangeWithTimeLimits(): void
    {
        $reader = $this->s3Reader([new Response(206, [], '0123456789')], 4096);

        $this->assertSame(4096, $reader->getSize());
        $this->assertSame('0123456789', $reader->read(10, 19));

        $this->assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('/uploads/upload/abc/deck.pptx', $request->getUri()->getPath());
        $this->assertSame('bytes=10-19', $request->getHeaderLine('Range'));
        $this->assertSame(2, $this->history[0]['options']['connect_timeout']);
        $this->assertSame(5, $this->history[0]['options']['timeout']);
    }

    public function testS3ReaderDoesNotRetryAFailedRead(): void
    {
        $reader = $this->s3Reader([new Response(500), new Response(206, [], '0123456789')], 4096);

        try {
            $reader->read(10, 19);
            $this->fail('a failed read must not return bytes');
        } catch (UploadIntegrityCheckFailed) {
            $this->assertCount(1, $this->history);
        }
    }

    public function testS3ReaderFailsWhenStorageReturnsFewerBytesThanAskedFor(): void
    {
        $reader = $this->s3Reader([new Response(206, [], '01234')], 4096);

        $this->expectException(UploadIntegrityCheckFailed::class);
        $reader->read(10, 19);
    }

    public function testS3ReaderFailsOnARangePastTheStatedSize(): void
    {
        $reader = $this->s3Reader([new Response(206, [], '0123456789')], 15);

        try {
            $reader->read(10, 19);
            $this->fail('a range past the stated size must not be read');
        } catch (UploadIntegrityCheckFailed) {
            $this->assertCount(0, $this->history);
        }
    }

    public function testS3ReaderDownloadsALocalCopyWithTimeLimitsAndRemovesIt(): void
    {
        $content = self::bytes(64);
        $reader = $this->s3Reader([new Response(200, [], $content)], 64);

        $seen = $reader->withLocalCopy(fn(string $copy): array => [$copy, file_get_contents($copy)]);

        $this->assertSame($content, $seen[1]);
        $this->assertFileDoesNotExist($seen[0]);
        $this->assertCount(1, $this->history);
        $this->assertSame('', $this->history[0]['request']->getHeaderLine('Range'));
        $this->assertSame($seen[0], $this->history[0]['options']['sink']);
        $this->assertSame(2, $this->history[0]['options']['connect_timeout']);
        $this->assertSame(20, $this->history[0]['options']['timeout']);
    }

    public function testS3ReaderKeepsTheLocalCopyInAPrivateDirectoryUnderTheExtensionOfTheStoredFile(): void
    {
        $before = glob(sys_get_temp_dir() . '/upload_integrity_*');
        $reader = $this->s3Reader([new Response(200, [], self::bytes(64))], 64);

        [$copy, $directoryMode] = $reader->withLocalCopy(fn(string $copy): array => [$copy, fileperms(dirname($copy)) & 0777]);

        $this->assertStringEndsWith('.pptx', $copy);
        $this->assertSame(0700, $directoryMode);
        $this->assertDirectoryDoesNotExist(dirname($copy));
        $this->assertSame($before, glob(sys_get_temp_dir() . '/upload_integrity_*'));
    }

    public function testS3ReaderRemovesTheLocalCopyWhenTheCallbackThrows(): void
    {
        $reader = $this->s3Reader([new Response(200, [], self::bytes(64))], 64);

        try {
            $reader->withLocalCopy(function (string $copy): void {
                throw new RuntimeException('callback failed');
            });
            $this->fail('the callback exception must reach the caller');
        } catch (RuntimeException $ex) {
            $this->assertSame('callback failed', $ex->getMessage());
            $this->assertDirectoryDoesNotExist(dirname($this->history[0]['options']['sink']));
        }
    }

    public function testS3ReaderDoesNotRetryAFailedDownloadAndRemovesTheLocalCopy(): void
    {
        $reader = $this->s3Reader([new Response(500), new Response(200, [], self::bytes(64))], 64);
        $called = false;

        try {
            $reader->withLocalCopy(function (string $copy) use (&$called): void {
                $called = true;
            });
            $this->fail('a failed download must not reach the callback');
        } catch (UploadIntegrityCheckFailed) {
            $this->assertFalse($called);
            $this->assertCount(1, $this->history);
            $this->assertDirectoryDoesNotExist(dirname($this->history[0]['options']['sink']));
        }
    }

    public function testS3ReaderFailsWhenTheDownloadIsShorterThanTheStatedSize(): void
    {
        $reader = $this->s3Reader([new Response(200, [], self::bytes(32))], 64);
        $called = false;

        try {
            $reader->withLocalCopy(function (string $copy) use (&$called): void {
                $called = true;
            });
            $this->fail('an incomplete download must not reach the callback');
        } catch (UploadIntegrityCheckFailed) {
            $this->assertFalse($called);
            $this->assertDirectoryDoesNotExist(dirname($this->history[0]['options']['sink']));
        }
    }
}
