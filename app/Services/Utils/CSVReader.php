<?php namespace App\Services\Utils;
/**
 * Copyright 2019 OpenStack Foundation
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

use Illuminate\Support\Facades\Log;
use Iterator;
use models\exceptions\ValidationException;

/**
 * Class CSVReader
 * @package App\Services\Utils
 */
final class CSVReader implements Iterator {

    private $position = 0;
    /**
     * @var array
     */
    private $lines = [];
    /**
     * @var array
     */
    private $header = [];
    /**
     * normalized header names that more than one header cell produced
     * @var array
     */
    private $ambiguous_columns = [];

    /**
     * CSVReader constructor.
     * @param array $header
     * @param array $lines
     * @param array $ambiguous_columns
     */
    private function __construct(array $header, array $lines, array $ambiguous_columns = [])
    {
        $this->header = $header;
        $this->lines  = $lines;
        $this->ambiguous_columns = $ambiguous_columns;
        Log::debug(sprintf("CSVReader::__construct header %s lines %s", json_encode($header), json_encode($lines)));
    }

    /**
     * @param string $content
     * @return array
     */
    public static function buildFrom(string $content):CSVReader
    {
        try {
            $data = str_getcsv($content, "\n");
            $header = [];
            $ambiguous_columns = [];
            $lines = [];
            foreach ($data as $idx => $row) {
                $row = str_getcsv($row, ",");
                if ($idx === 0) {
                    foreach ($row as $idx => $val) {
                        // remove BOM
                        $val = str_replace("\xEF\xBB\xBF", '', $val);
                        $val = self::normalizeColumnName($val);
                        Log::debug(sprintf("CSVReader::buildFrom adding %s to header", $val));
                        if (in_array($val, $header, true)) {
                            Log::warning(sprintf("CSVReader::buildFrom more than one column is named %s, rows only keep the last one", $val));
                            $ambiguous_columns[] = $val;
                        }
                        $header[] = $val;
                    }
                    continue;
                }
                $line = [];
                for ($i = 0; $i < count($header); $i++) {
                    $line[$header[$i]] = $row[$i] ?? '';
                }
                $lines[] = $line;

            } //parse the items in rows
            return new CSVReader($header, $lines, array_values(array_unique($ambiguous_columns)));
        }
        catch(\Exception $ex){
            Log::error($ex);
            throw new ValidationException("CSV is not valid.");
        }
    }

    /**
     * @param string $colName
     * @return bool
     */
    public function hasColumn(string $colName):bool {
        return in_array(trim(self::normalizeColumnName($colName)), $this->header);
    }

    /**
     * True when more than one header cell produced this column name, e.g. a duplicated header or
     * two names that transliterate alike ( "东" and "西" both become "?" ): the row only keeps the
     * last cell, so the value can not be attributed to either column.
     * @param string $colName
     * @return bool
     */
    public function isAmbiguousColumn(string $colName):bool {
        $colName = self::normalizeColumnName($colName);
        // exact form for row keys, trimmed form for names built from data ( as hasColumn() )
        return in_array($colName, $this->ambiguous_columns, true)
            || in_array(trim($colName), $this->ambiguous_columns, true);
    }

    /**
     * Header names are transliterated to ASCII when the file is read ( "Café" becomes "Cafe" ),
     * so row keys are the normalized form. Callers that build a column name from data ( a badge
     * feature name, a question label ) must normalize it the same way before using it as a row
     * key or comparing it with one.
     * @param string $colName
     * @return string
     */
    public static function normalizeColumnName(string $colName):string {
        if (mb_detect_encoding($colName) != 'UTF-8') return $colName;
        $ascii = iconv('utf-8', 'ascii//TRANSLIT', $colName);
        return $ascii === false ? $colName : $ascii;
    }

    /**
     * Return the current element
     * @link https://php.net/manual/en/iterator.current.php
     * @return mixed Can return any type.
     * @since 5.0.0
     */
    public function current()
    {
        return $this->lines[$this->position];
    }

    /**
     * Move forward to next element
     * @link https://php.net/manual/en/iterator.next.php
     * @return void Any returned value is ignored.
     * @since 5.0.0
     */
    public function next()
    {
        ++$this->position;
    }

    /**
     * Return the key of the current element
     * @link https://php.net/manual/en/iterator.key.php
     * @return mixed scalar on success, or null on failure.
     * @since 5.0.0
     */
    public function key()
    {
        return $this->position;
    }

    /**
     * Checks if current position is valid
     * @link https://php.net/manual/en/iterator.valid.php
     * @return boolean The return value will be casted to boolean and then evaluated.
     * Returns true on success or false on failure.
     * @since 5.0.0
     */
    public function valid()
    {
        return isset($this->lines[$this->position]);
    }

    /**
     * Rewind the Iterator to the first element
     * @link https://php.net/manual/en/iterator.rewind.php
     * @return void Any returned value is ignored.
     * @since 5.0.0
     */
    public function rewind()
    {
        $this->position = 0;
    }

    public function count():int{
        return count($this->lines);
    }
}