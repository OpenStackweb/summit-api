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

use App\Services\FileSystem\UploadIntegrity\PptxIntegrityStrategy;
use App\Services\FileSystem\UploadIntegrity\UploadIntegrityCheckFailed;
use PHPUnit\Framework\TestCase;

/**
 * Class PptxIntegrityStrategyTest
 * fixtures/plain.pptx is a one-slide deck written by python-pptx 1.0.2. fixtures/locked.pptx
 * is that deck encrypted by msoffcrypto-tool 6.1.0 with the password "fixture-password".
 * ZipFixtureBuilder makes every other archive.
 * @package Tests\Unit\Services\UploadIntegrity
 */
class PptxIntegrityStrategyTest extends TestCase
{
    private const TAIL = 65557;

    private const DECK = ['[Content_Types].xml' => '<Types/>', 'ppt/presentation.xml' => '<p:presentation/>'];

    private static function fixture(string $name): string
    {
        return file_get_contents(__DIR__ . '/fixtures/' . $name);
    }

    /**
     * A deck larger than the tail read: the media entry alone is 200,000 bytes.
     */
    private static function largeDeck(string $comment = '', bool $zip64 = false, string $zip64Extra = ''): string
    {
        return ZipFixtureBuilder::build(
            ['ppt/media/image1.bin' => str_repeat("\x5a", 200000)] + self::DECK,
            comment: $comment,
            zip64: $zip64,
            zip64Extra: $zip64Extra,
        );
    }

    private static function check(string $content, ?RecordingFileReader &$reader = null): ?string
    {
        $reader = new RecordingFileReader($content);
        return (new PptxIntegrityStrategy())->check($reader);
    }

    public function testADeckWrittenByPythonPptxPasses(): void
    {
        $this->assertNull(self::check(self::fixture('plain.pptx')));
    }

    public function testASyntheticDeckPasses(): void
    {
        $this->assertNull(self::check(ZipFixtureBuilder::build(self::DECK)));
    }

    public function testALargeDeckIsReadByItsHeadAndTailOnly(): void
    {
        $deck = self::largeDeck();
        $size = strlen($deck);

        $this->assertNull(self::check($deck, $reader));
        $this->assertSame([[0, 7], [$size - self::TAIL, $size - 1]], $reader->ranges);
    }

    public function testAPasswordLockedDeckIsRejectedAfterTheHeadRead(): void
    {
        $this->assertSame(PptxIntegrityStrategy::ReasonProtected, self::check(self::fixture('locked.pptx'), $reader));
        $this->assertSame([[0, 7]], $reader->ranges);
    }

    public function testAFileThatIsNotAZipIsRejected(): void
    {
        $this->assertSame(PptxIntegrityStrategy::ReasonNotValid, self::check("%PDF-1.7\n" . str_repeat('x', 500), $reader));
        $this->assertSame([[0, 7]], $reader->ranges);
    }

    public function testAnEmptyFileIsRejectedWithoutARead(): void
    {
        $this->assertSame(PptxIntegrityStrategy::ReasonNotValid, self::check('', $reader));
        $this->assertSame([], $reader->ranges);
    }

    public function testAFileShorterThanTheHeadReadIsRejected(): void
    {
        $this->assertSame(PptxIntegrityStrategy::ReasonNotValid, self::check("PK\x03", $reader));
        $this->assertSame([[0, 2]], $reader->ranges);
    }

    public function testAnEmptyZipIsRejected(): void
    {
        $this->assertSame(PptxIntegrityStrategy::ReasonNotValid, self::check(ZipFixtureBuilder::build([])));
    }

    public function testADeckCutInHalfIsRejectedAsIncomplete(): void
    {
        $plain = self::fixture('plain.pptx');
        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check(substr($plain, 0, intdiv(strlen($plain), 2))));

        $large = self::largeDeck();
        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check(substr($large, 0, intdiv(strlen($large), 2))));
    }

    public function testADeckCutAfterAnEmbeddedArchiveIsRejectedAsIncomplete(): void
    {
        // The embedded archive is a complete deck. A file cut at its last byte ends with
        // its end record, and the bytes before that record are its own directory.
        $embedded = ZipFixtureBuilder::build(self::DECK);
        $name = 'ppt/embeddings/deck.pptx';
        $outer = ZipFixtureBuilder::build([$name => $embedded] + self::DECK);
        $cut = substr($outer, 0, 30 + strlen($name) + strlen($embedded));

        $this->assertSame(substr($embedded, -22), substr($cut, -22));
        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check($cut));
    }

    public function testAnEndRecordSignatureInsideTheCommentDoesNotHideTheRealRecord(): void
    {
        // The comment is itself a well-formed end record whose own comment length is zero,
        // so it also ends at the end of the file. Its directory offset points at a local header.
        $comment = ZipFixtureBuilder::endRecord(2, 46, 0);
        $deck = ZipFixtureBuilder::build(self::DECK, comment: $comment);

        $this->assertNull(self::check($deck));
    }

    public function testAnArchiveWithBytesAfterItsEndRecordIsRejectedAsIncomplete(): void
    {
        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check(ZipFixtureBuilder::build(self::DECK) . 'trailing bytes'));
    }

    public function testAnEndRecordWithAWrongDirectoryOffsetIsRejectedAsIncomplete(): void
    {
        $deck = ZipFixtureBuilder::build(self::DECK);
        $end = ZipFixtureBuilder::readEndRecord($deck);
        $moved = ZipFixtureBuilder::withEndRecord($deck, $end['entries'], $end['size'], $end['offset'] - 3);

        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check($moved));
    }

    public function testAnEndRecordWhoseDirectoryRunsPastTheRecordIsRejectedAsIncomplete(): void
    {
        $deck = ZipFixtureBuilder::build(self::DECK);
        $end = ZipFixtureBuilder::readEndRecord($deck);
        $grown = ZipFixtureBuilder::withEndRecord($deck, $end['entries'], $end['size'] + 1, $end['offset']);

        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check($grown));
    }

    public function testAnEndRecordThatNamesASecondDiskIsRejectedAsIncomplete(): void
    {
        $deck = ZipFixtureBuilder::build(self::DECK);
        $end = ZipFixtureBuilder::readEndRecord($deck);
        $record = "PK\x05\x06" . pack('vvvvVVv', 1, 1, $end['entries'], $end['entries'], $end['size'], $end['offset'], 0);

        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check(substr($deck, 0, -22) . $record));
    }

    public function testAZipWithNoContentTypesEntryIsRejected(): void
    {
        $zip = ZipFixtureBuilder::build(['ppt/presentation.xml' => '<p:presentation/>', 'readme.txt' => 'hello']);

        $this->assertSame(PptxIntegrityStrategy::ReasonNotValid, self::check($zip));
    }

    public function testAContentTypesEntryInASubfolderDoesNotCount(): void
    {
        $zip = ZipFixtureBuilder::build(['x/[Content_Types].xml' => '<Types/>', 'ppt/presentation.xml' => '<p:presentation/>']);

        $this->assertSame(PptxIntegrityStrategy::ReasonNotValid, self::check($zip));
    }

    public function testAWordDocumentUnderADeckNameIsRejected(): void
    {
        $zip = ZipFixtureBuilder::build(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>']);

        $this->assertSame(PptxIntegrityStrategy::ReasonNotValid, self::check($zip));
    }

    public function testAClassicArchiveWithTheLargestEntryCountIsNotTakenForZip64(): void
    {
        // 65,535 entries fit a classic end record, and the same number is the ZIP64
        // placeholder. With no ZIP64 locator the number is the count. The directory is
        // over 1 MiB, so the check cannot finish, and that is not a reject.
        $entries = self::DECK;
        for ($i = count($entries); $i < 65535; $i++) {
            $entries[sprintf('ppt/s/%05d.xml', $i)] = '';
        }
        $deck = ZipFixtureBuilder::build($entries);
        $this->assertSame(65535, ZipFixtureBuilder::readEndRecord($deck)['entries']);

        $this->expectException(UploadIntegrityCheckFailed::class);
        $this->expectExceptionMessage('larger than 1 MiB');
        self::check($deck);
    }

    public function testADirectoryCutInsideAnEntryNameIsRejected(): void
    {
        // The stated directory size ends 4 bytes into the name of the second entry: "ppt/".
        $deck = ZipFixtureBuilder::build(self::DECK);
        $end = ZipFixtureBuilder::readEndRecord($deck);
        $firstEntry = 46 + strlen('[Content_Types].xml');
        $cut = ZipFixtureBuilder::withEndRecord($deck, $end['entries'], $firstEntry + 46 + 4, $end['offset']);

        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check($cut));
    }

    public function testADamagedRecordAfterTheDeckEntriesIsRejectedAsIncomplete(): void
    {
        $deck = ZipFixtureBuilder::build(self::DECK + ['ppt/slides/slide1.xml' => '<p:sld/>']);
        $end = ZipFixtureBuilder::readEndRecord($deck);
        $thirdRecord = $end['offset'] + 46 + strlen('[Content_Types].xml') + 46 + strlen('ppt/presentation.xml');
        $damaged = substr_replace($deck, 'XXXX', $thirdRecord, 4);

        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check($damaged));
    }

    public function testAnEntryEncryptedByAZipToolIsRejectedAsProtected(): void
    {
        // ECMA-376 Part 2: a package does not use the encryption of the ZIP specification.
        $entries = self::DECK + ['ppt/media/image1.bin' => 'image'];
        $deck = ZipFixtureBuilder::build($entries);
        $record = ZipFixtureBuilder::readEndRecord($deck)['offset'];

        foreach (array_keys($entries) as $name) {
            // bit 0 of the general purpose flag of this record alone
            $encrypted = substr_replace($deck, pack('v', 1), $record + 8, 2);
            $this->assertSame(PptxIntegrityStrategy::ReasonProtected, self::check($encrypted), $name);
            $record += 46 + strlen($name);
        }
    }

    public function testAnEntryCountThatDiffersFromTheDirectoryIsRejectedAsIncomplete(): void
    {
        $deck = ZipFixtureBuilder::build(self::DECK);
        $end = ZipFixtureBuilder::readEndRecord($deck);

        foreach ([1, 3] as $stated) {
            $wrong = ZipFixtureBuilder::withEndRecord($deck, $stated, $end['size'], $end['offset']);
            $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check($wrong));
        }
    }

    public function testADigitalSignatureRecordAtTheEndOfTheDirectoryPasses(): void
    {
        // ECMA-376 Part 2, Annex C: a consumer reads this record and ignores its data.
        $deck = ZipFixtureBuilder::build(self::DECK);
        $end = ZipFixtureBuilder::readEndRecord($deck);
        $signature = "PK\x05\x05" . pack('v', 8) . 'sigdata!';
        $signed = substr($deck, 0, -22) . $signature
            . ZipFixtureBuilder::endRecord($end['entries'], $end['size'] + strlen($signature), $end['offset']);

        $this->assertNull(self::check($signed));
    }

    public function testADigitalSignatureRecordThatDoesNotEndTheDirectoryIsRejectedAsIncomplete(): void
    {
        $deck = ZipFixtureBuilder::build(self::DECK);
        $end = ZipFixtureBuilder::readEndRecord($deck);
        $signature = "PK\x05\x05" . pack('v', 64) . 'sigdata!';
        $signed = substr($deck, 0, -22) . $signature
            . ZipFixtureBuilder::endRecord($end['entries'], $end['size'] + strlen($signature), $end['offset']);

        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check($signed));
    }

    public function testCentralEntriesWithExtraFieldsAndCommentsPass(): void
    {
        $deck = ZipFixtureBuilder::build(
            ['docProps/app.xml' => '<Properties/>'] + self::DECK,
            entryExtra: pack('vv', 0xCAFE, 6) . 'PK' . "\x01\x02" . 'xx',
            entryComment: 'a comment',
        );

        $this->assertNull(self::check($deck));
    }

    public function testAnUpperCasePptFolderPasses(): void
    {
        $this->assertNull(self::check(ZipFixtureBuilder::build(['[Content_Types].xml' => '<Types/>', 'PPT/presentation.xml' => '<p:presentation/>'])));
    }

    public function testADeckWithDataDescriptorsPasses(): void
    {
        $this->assertNull(self::check(ZipFixtureBuilder::build(self::DECK, dataDescriptors: true)));
    }

    public function testAZip64DeckPasses(): void
    {
        $deck = self::largeDeck(zip64: true);
        $size = strlen($deck);

        $this->assertNull(self::check($deck, $reader));
        $this->assertSame([[0, 7], [$size - self::TAIL, $size - 1]], $reader->ranges);
    }

    public function testAZip64DeckWithItsRecordsOutsideTheTailPasses(): void
    {
        // A comment of the largest size puts the classic record at the first byte of the tail.
        // The locator, the ZIP64 record (with extensible data) and the directory are before it.
        $deck = self::largeDeck(comment: str_repeat('c', 65535), zip64: true, zip64Extra: str_repeat("\0", 32));
        $size = strlen($deck);
        $record = $size - self::TAIL;

        $this->assertNull(self::check($deck, $reader));
        $this->assertSame([0, 7], $reader->ranges[0]);
        $this->assertSame([$record, $size - 1], $reader->ranges[1]);
        $this->assertSame([$record - 20, $record - 1], $reader->ranges[2]);
        $this->assertCount(5, $reader->ranges);
        $this->assertLessThan(8 + self::TAIL + 1024, $reader->bytesRead());
    }

    public function testAZip64DeckWithADamagedLocatorIsRejectedAsIncomplete(): void
    {
        $deck = self::largeDeck(zip64: true);
        $locator = strlen($deck) - 22 - 20;
        $damaged = substr_replace($deck, "XXXX", $locator, 4);

        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check($damaged));
    }

    public function testAZip64RecordThatRunsPastItsLocatorIsRejectedAsIncomplete(): void
    {
        $deck = self::largeDeck(zip64: true);
        $record = strlen($deck) - 22 - 20 - 56;
        $this->assertSame("PK\x06\x06", substr($deck, $record, 4));
        $grown = substr_replace($deck, pack('P', 45), $record + 4, 8);

        $this->assertSame(PptxIntegrityStrategy::ReasonIncomplete, self::check($grown));
    }

    public function testADirectoryThatStartsBeforeTheTailCostsOneMoreRead(): void
    {
        $entries = self::DECK;
        for ($i = 0; $i < 1500; $i++) {
            $entries[sprintf('ppt/slides/slide-with-a-long-name-%05d.xml', $i)] = '';
        }
        $deck = ZipFixtureBuilder::build($entries);
        $size = strlen($deck);
        $end = ZipFixtureBuilder::readEndRecord($deck);

        $this->assertLessThan($size - self::TAIL, $end['offset']);
        $this->assertNull(self::check($deck, $reader));
        $this->assertSame(
            [[0, 7], [$size - self::TAIL, $size - 1], [$end['offset'], $end['offset'] + $end['size'] - 1]],
            $reader->ranges
        );
    }

    public function testADirectoryOverOneMebibyteBeforeTheTailIsACheckFailure(): void
    {
        $entries = self::DECK;
        for ($i = 0; $i < 12000; $i++) {
            $entries[sprintf('ppt/slides/slide-with-a-very-long-name-for-the-directory-%05d.xml', $i)] = '';
        }
        $deck = ZipFixtureBuilder::build($entries);
        $end = ZipFixtureBuilder::readEndRecord($deck);
        $this->assertGreaterThan(1024 * 1024, $end['size']);
        $reader = new RecordingFileReader($deck);

        try {
            (new PptxIntegrityStrategy())->check($reader);
            $this->fail('a directory this large must not be read');
        } catch (UploadIntegrityCheckFailed) {
            $this->assertLessThan(8 + self::TAIL + 1024, $reader->bytesRead());
        }
    }

    public function testManyFalseEndRecordsThatNeedAReadAreACheckFailure(): void
    {
        // Each false record ends at the end of the file and points at a directory before
        // the tail, so each one costs a ranged read. The check stops after a few.
        $comment = '';
        for ($i = 0; $i < 40; $i++) {
            $comment = ZipFixtureBuilder::endRecord(1, 46, 30, $comment);
        }
        $deck = self::largeDeck(comment: $comment);
        $reader = new RecordingFileReader($deck);

        try {
            (new PptxIntegrityStrategy())->check($reader);
            $this->fail('the check must stop');
        } catch (UploadIntegrityCheckFailed) {
            $this->assertLessThanOrEqual(7, count($reader->ranges));
        }
    }

    public function testAFailedReadIsACheckFailureAndNotAReject(): void
    {
        $reader = new RecordingFileReader(self::largeDeck(), failOnRead: 2);

        $this->expectException(UploadIntegrityCheckFailed::class);
        (new PptxIntegrityStrategy())->check($reader);
    }
}
