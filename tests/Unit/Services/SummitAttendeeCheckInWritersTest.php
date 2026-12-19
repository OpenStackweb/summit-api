<?php namespace Tests\Unit\Services;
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
use PHPUnit\Framework\TestCase;

/**
 * ADR-005: the attendee check in flag has three writers and each of them records the change
 * through ISummitAttendeeCheckInLogService. A new caller of SummitAttendee::setSummitHallCheckedIn
 * bypasses the audit log unless it does the same, so it has to be reviewed and listed here.
 *
 * Class SummitAttendeeCheckInWritersTest
 * @package Tests\Unit\Services
 */
final class SummitAttendeeCheckInWritersTest extends TestCase
{
    // file (relative to app/) => number of calls to setSummitHallCheckedIn
    private const WRITERS = [
        'Models/Foundation/Summit/Factories/SummitAttendeeFactory.php' => 1,
        'Services/Model/AttendeeService.php' => 1,
        'Services/Model/Imp/SummitOrderService.php' => 1,
    ];

    public function testOnlyTheKnownWritersSetTheCheckInFlag(): void
    {
        $app_dir = realpath(__DIR__ . '/../../../app');
        $this->assertNotFalse($app_dir);

        $found = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($app_dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') continue;
            $calls = preg_match_all('/->\s*setSummitHallCheckedIn\s*\(/', file_get_contents($file->getPathname()));
            if ($calls > 0)
                $found[substr($file->getPathname(), strlen($app_dir) + 1)] = $calls;
        }

        ksort($found);
        $expected = self::WRITERS;
        ksort($expected);

        $this->assertSame(
            $expected,
            $found,
            'The callers of SummitAttendee::setSummitHallCheckedIn changed. Every writer of the check in flag ' .
            'must record the change with ISummitAttendeeCheckInLogService::log (ADR-005) before it is listed here.'
        );
    }
}
