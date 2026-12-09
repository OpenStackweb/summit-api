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

/**
 * Class ZipFixtureBuilder
 * Writes zip archives byte by byte, so a test controls every record.
 * Entries are stored (no compression).
 * @package Tests\Unit\Services\UploadIntegrity
 */
final class ZipFixtureBuilder
{
    /**
     * @param array<string, string> $entries name => data
     * @param string $comment archive comment
     * @param bool $zip64 write a ZIP64 end record and locator, with placeholders in the classic record
     * @param string $zip64Extra extensible data of the ZIP64 end record
     * @param bool $dataDescriptors write sizes and CRC after the data of each entry
     * @param string $entryExtra extra field of each central directory entry
     * @param string $entryComment comment of each central directory entry
     * @return string
     */
    public static function build(
        array $entries,
        string $comment = '',
        bool $zip64 = false,
        string $zip64Extra = '',
        bool $dataDescriptors = false,
        string $entryExtra = '',
        string $entryComment = '',
    ): string {
        $flags = $dataDescriptors ? 0x0008 : 0;
        $body = '';
        $directory = '';
        foreach ($entries as $name => $data) {
            $name = (string)$name;
            $offset = strlen($body);
            $crc = crc32($data);
            $size = strlen($data);
            $body .= "PK\x03\x04" . pack(
                'vvvvvVVVvv',
                20, $flags, 0, 0, 0x21,
                $dataDescriptors ? 0 : $crc,
                $dataDescriptors ? 0 : $size,
                $dataDescriptors ? 0 : $size,
                strlen($name), 0
            ) . $name . $data;
            if ($dataDescriptors) {
                $body .= "PK\x07\x08" . pack('VVV', $crc, $size, $size);
            }
            $directory .= "PK\x01\x02" . pack(
                'vvvvvvVVVvvvvvVV',
                20, 20, $flags, 0, 0, 0x21, $crc, $size, $size, strlen($name), strlen($entryExtra), strlen($entryComment), 0, 0, 0, $offset
            ) . $name . $entryExtra . $entryComment;
        }
        $directoryOffset = strlen($body);
        $count = count($entries);
        $end = '';
        if ($zip64) {
            $recordOffset = $directoryOffset + strlen($directory);
            $end .= "PK\x06\x06" . pack('PvvVVPPPP', 44 + strlen($zip64Extra), 45, 45, 0, 0, $count, $count, strlen($directory), $directoryOffset) . $zip64Extra;
            $end .= "PK\x06\x07" . pack('VPV', 0, $recordOffset, 1);
            $end .= self::endRecord(0xFFFF, 0xFFFFFFFF, 0xFFFFFFFF, $comment);
        } else {
            $end .= self::endRecord($count, strlen($directory), $directoryOffset, $comment);
        }
        return $body . $directory . $end;
    }

    /**
     * A classic end-of-central-directory record.
     */
    public static function endRecord(int $entries, int $directorySize, int $directoryOffset, string $comment = ''): string
    {
        return "PK\x05\x06" . pack('vvvvVVv', 0, 0, $entries, $entries, $directorySize, $directoryOffset, strlen($comment)) . $comment;
    }

    /**
     * Replaces the classic end record of an archive that has no comment.
     */
    public static function withEndRecord(string $zip, int $entries, int $directorySize, int $directoryOffset): string
    {
        return substr($zip, 0, -22) . self::endRecord($entries, $directorySize, $directoryOffset);
    }

    /**
     * @return array{entries: int, size: int, offset: int} fields of the classic end record of an archive that has no comment
     */
    public static function readEndRecord(string $zip): array
    {
        return unpack('vdisk/vdirectoryDisk/vdiskEntries/ventries/Vsize/Voffset', $zip, strlen($zip) - 18);
    }
}
