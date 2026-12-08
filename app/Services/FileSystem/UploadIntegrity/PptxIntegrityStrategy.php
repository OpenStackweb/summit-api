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
use Closure;

/**
 * Class PptxIntegrityStrategy
 * Checks a .pptx from its first 8 bytes and its last 65,557 bytes: the container
 * type, a complete zip end record, and the entry names in the central directory.
 * It never reads the whole file and never reads the data of an entry.
 * @package App\Services\FileSystem\UploadIntegrity
 */
final class PptxIntegrityStrategy implements IUploadIntegrityStrategy
{
    const ReasonProtected = 'protected (password or rights management) or not a valid .pptx file';
    const ReasonNotValid = 'not a valid .pptx file';
    const ReasonIncomplete = 'an incomplete or damaged .pptx file';

    // an end record (22 bytes) and the largest archive comment (65,535 bytes)
    const TailSize = 65557;
    const MaxDirectoryRead = 1048576;
    // The locator, the ZIP64 record and the directory of one archive can each be before
    // the tail. More reads than that come from false end records.
    const MaxExtraReads = 4;

    // bit 0 of the general purpose flag of an entry
    private const EncryptedFlag = 0x0001;
    private const OleMagic = "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1";
    private const LocalHeader = "PK\x03\x04";
    private const CentralHeader = "PK\x01\x02";
    private const DigitalSignature = "PK\x05\x05";
    private const EndRecord = "PK\x05\x06";
    private const Zip64EndRecord = "PK\x06\x06";
    private const Zip64Locator = "PK\x06\x07";

    public function check(IUploadFileReader $reader): ?string
    {
        $size = $reader->getSize();
        if ($size < 1) {
            return self::ReasonNotValid;
        }
        $head = $reader->read(0, min($size, 8) - 1);
        if ($head === self::OleMagic) {
            // an encrypted or rights-managed deck, or a legacy .ppt: all are OLE containers
            return self::ReasonProtected;
        }
        if (substr($head, 0, 4) !== self::LocalHeader) {
            return self::ReasonNotValid;
        }

        $tailStart = max(0, $size - self::TailSize);
        $tail = $reader->read($tailStart, $size - 1);
        $extraReads = 0;
        // bytes at an absolute offset: from the tail when they are inside it, else one more ranged read
        $bytesAt = function (int $offset, int $length) use ($reader, $size, $tail, $tailStart, &$extraReads): ?string {
            if ($offset < 0 || $length < 1 || $offset > $size - $length) {
                return null;
            }
            if ($offset >= $tailStart) {
                return substr($tail, $offset - $tailStart, $length);
            }
            if (++$extraReads > self::MaxExtraReads) {
                throw new UploadIntegrityCheckFailed("too many end records to check");
            }
            return $reader->read($offset, $offset + $length - 1);
        };

        $found = $this->findCentralDirectory($size, $tail, $tailStart, $bytesAt);
        if (is_null($found)) {
            return self::ReasonIncomplete;
        }
        return $this->checkDirectory($found['directory'], $found['entries']);
    }

    /**
     * Searches backward for an end record that describes a complete archive, and returns
     * the central directory read at the absolute offset that record gives, with the
     * number of entries that record states.
     * A signature alone proves nothing: a truncated deck can end with the end record of
     * an embedded workbook, and an archive comment can hold the signature.
     */
    private function findCentralDirectory(int $size, string $tail, int $tailStart, Closure $bytesAt): ?array
    {
        $tailLength = strlen($tail);
        $position = $tailLength;
        while ($position > 0) {
            $position = strrpos($tail, self::EndRecord, $position - 1 - $tailLength);
            if ($position === false) {
                break;
            }
            $record = $tailStart + $position;
            if ($record + 22 > $size) {
                continue;
            }
            $end = unpack('vdisk/vdirectoryDisk/vdiskEntries/ventries/VdirectorySize/VdirectoryOffset/vcommentLength', $tail, $position + 4);
            if ($record + 22 + $end['commentLength'] !== $size) {
                continue;
            }
            $limit = $record;
            $hasPlaceholder = in_array(0xFFFF, [$end['disk'], $end['directoryDisk'], $end['diskEntries'], $end['entries']], true)
                || in_array(0xFFFFFFFF, [$end['directorySize'], $end['directoryOffset']], true);
            if ($hasPlaceholder) {
                // The largest value of a field is also a real value: 65,535 entries fit a
                // classic record. It is a placeholder only when a ZIP64 record is there.
                $zip64 = $this->readZip64EndRecord($record, $bytesAt);
                if (!is_null($zip64)) {
                    $end = $zip64;
                    $limit = $zip64['recordOffset'];
                }
            }
            if ($end['disk'] !== 0 || $end['directoryDisk'] !== 0 || $end['diskEntries'] !== $end['entries']) {
                continue;
            }
            $directoryOffset = $end['directoryOffset'];
            $directorySize = $end['directorySize'];
            if ($directoryOffset < 0 || $directorySize < 4 || $directoryOffset > $limit - $directorySize) {
                continue;
            }
            if ($directoryOffset < $tailStart && $directorySize > self::MaxDirectoryRead) {
                if ($bytesAt($directoryOffset, 4) !== self::CentralHeader) {
                    continue;
                }
                throw new UploadIntegrityCheckFailed("the central directory is larger than 1 MiB");
            }
            $directory = $bytesAt($directoryOffset, $directorySize);
            if (is_null($directory) || substr($directory, 0, 4) !== self::CentralHeader) {
                continue;
            }
            return ['directory' => $directory, 'entries' => $end['entries']];
        }
        return null;
    }

    /**
     * @param int $record absolute offset of the classic end record
     * @param Closure $bytesAt
     * @return array|null the fields of the classic record, taken from the ZIP64 record, and its offset
     */
    private function readZip64EndRecord(int $record, Closure $bytesAt): ?array
    {
        $locator = $bytesAt($record - 20, 20);
        if (is_null($locator) || substr($locator, 0, 4) !== self::Zip64Locator) {
            return null;
        }
        $where = unpack('Vdisk/PrecordOffset/Vdisks', $locator, 4);
        if ($where['disk'] !== 0 || $where['disks'] > 1 || $where['recordOffset'] < 0) {
            return null;
        }
        $fixed = $bytesAt($where['recordOffset'], 56);
        if (is_null($fixed) || substr($fixed, 0, 4) !== self::Zip64EndRecord) {
            return null;
        }
        $end = unpack('PrecordSize/vmadeBy/vneeded/Vdisk/VdirectoryDisk/PdiskEntries/Pentries/PdirectorySize/PdirectoryOffset', $fixed, 4);
        // the record, with its extensible data, ends at or before the locator
        if ($end['recordSize'] < 44 || $end['recordSize'] > $record - 20 - $where['recordOffset'] - 12) {
            return null;
        }
        $end['recordOffset'] = $where['recordOffset'];
        return $end;
    }

    /**
     * Reads every record of the directory, as zip readers do: a damaged record after the
     * deck entries is still a damaged archive.
     * @param string $directory
     * @param int $entries the number of entries the end record states
     * @return string|null null when each record is whole, none is encrypted, their number is
     * the stated one and the directory lists [Content_Types].xml at the root and an entry
     * under ppt/, else the reason
     */
    private function checkDirectory(string $directory, int $entries): ?string
    {
        $hasContentTypes = false;
        $hasPptEntry = false;
        $records = 0;
        $length = strlen($directory);
        $position = 0;
        while ($position < $length) {
            if (substr_compare($directory, self::DigitalSignature, $position, 4) === 0) {
                // An optional last record. ECMA-376 Part 2, Annex C: a consumer reads it and
                // ignores the signature data.
                if ($position + 6 > $length || $position + 6 + unpack('v', $directory, $position + 4)[1] !== $length) {
                    return self::ReasonIncomplete;
                }
                break;
            }
            if ($position + 46 > $length || substr_compare($directory, self::CentralHeader, $position, 4) !== 0) {
                return self::ReasonIncomplete;
            }
            $entry = unpack('vname/vextra/vcomment', $directory, $position + 28);
            $next = $position + 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
            if ($next > $length) {
                // the directory ends inside this record
                return self::ReasonIncomplete;
            }
            if (unpack('v', $directory, $position + 8)[1] & self::EncryptedFlag) {
                // Encrypted by a zip tool. ECMA-376 Part 2: a package does not use the
                // encryption of the ZIP specification, and the entry cannot be read without
                // its password or certificate.
                return self::ReasonProtected;
            }
            $name = substr($directory, $position + 46, $entry['name']);
            if ($name === '[Content_Types].xml') {
                $hasContentTypes = true;
            } elseif (strncasecmp($name, 'ppt/', 4) === 0) {
                $hasPptEntry = true;
            }
            $records++;
            $position = $next;
        }
        if ($records !== $entries) {
            return self::ReasonIncomplete;
        }
        return $hasContentTypes && $hasPptEntry ? null : self::ReasonNotValid;
    }
}
