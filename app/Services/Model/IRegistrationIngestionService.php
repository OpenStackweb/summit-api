<?php namespace App\Services\Model;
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

use App\Services\Apis\ExternalRegistrationFeeds\IExternalRegistrationFeed;
use models\exceptions\ValidationException;
use models\summit\Summit;
use models\summit\SummitAttendee;

/**
 * Interface IRegistrationIngestionService
 * @package App\Services\Model
 */
interface IRegistrationIngestionService
{
    /**
     * name of the lock the ingestion of a summit holds while it runs ( sprintf with the summit id )
     */
    const SummitIngestionLock = 'summit.%s.registration_ingestion.lock';

    public function ingestAllSummits():void;

    /**
     * One ingestion of a summit runs at a time.
     * @param Summit $summit
     * @return int the number of attendees that could not be ingested
     * @throws ValidationException another ingestion of the summit is already running
     * @throws \Exception the run as a whole failed ( no feed, no default badge type, the feed did not answer )
     */
    public function ingestSummit(Summit $summit): int;

    /**
     * @param int $summit_id
     * @param int $index
     * @param array $external_attendee
     * @param IExternalRegistrationFeed $feed
     * @return SummitAttendee|null
     */
    public function ingestExternalAttendee(int $summit_id, int $index, array $external_attendee, IExternalRegistrationFeed $feed):?SummitAttendee;
}