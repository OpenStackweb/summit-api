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

use App\Services\Apis\ExternalRegistrationFeeds\IExternalRegistrationFeed;
use App\Services\Model\IRegistrationIngestionService;
use App\Services\Model\Strategies\TicketFinder\Strategies\TicketFinderByExternalFeedStrategy;
use Mockery;
use models\summit\ISummitAttendeeRepository;
use models\summit\ISummitAttendeeTicketRepository;
use models\summit\Summit;
use models\summit\SummitAttendee;
use models\summit\SummitAttendeeTicket;
use Tests\TestCase;

/**
 * The ticket finder asks the external registration feed for an attendee it does not have locally
 * and ingests it. The ingestion returns null when it fails: the finder then finds no ticket.
 */
final class TicketFinderByExternalFeedStrategyTest extends TestCase
{
    private const QRCode = 'QR-CODE-OF-EXTERNAL-ATTENDEE-1';

    private const ExternalAttendeeId = 'EXTERNAL-ATTENDEE-1';

    private const AttendeeEmail = 'external.attendee@example.com';

    public function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testFindByQRCodeFindsNoTicketWhenTheAttendeeCouldNotBeIngested(): void
    {
        $this->assertNull($this->finder(self::QRCode, null)->find());
    }

    public function testFindByEmailFindsNoTicketWhenTheAttendeeCouldNotBeIngested(): void
    {
        $this->assertNull($this->finder(self::AttendeeEmail, null)->find());
    }

    public function testFindReturnsTheFirstTicketOfTheIngestedAttendee(): void
    {
        $ticket = Mockery::mock(SummitAttendeeTicket::class);
        $attendee = Mockery::mock(SummitAttendee::class);
        $attendee->shouldReceive('getFirstTicket')->andReturn($ticket);

        $this->assertSame($ticket, $this->finder(self::QRCode, $attendee)->find());
        $this->assertSame($ticket, $this->finder(self::AttendeeEmail, $attendee)->find());
    }

    /**
     * A finder for an attendee that is not stored locally and that the feed has.
     *
     * @param string $ticket_criteria a QR code of the feed or an email
     * @param SummitAttendee|null $ingested_attendee what the ingestion of the attendee returns
     */
    private function finder(string $ticket_criteria, ?SummitAttendee $ingested_attendee): TicketFinderByExternalFeedStrategy
    {
        $summit = Mockery::mock(Summit::class);
        $summit->shouldReceive('getId')->andReturn(1);

        $feed = Mockery::mock(IExternalRegistrationFeed::class);
        $feed->shouldReceive('isValidQRCode')->andReturn($ticket_criteria === self::QRCode);
        $feed->shouldReceive('getExternalUserIdFromQRCode')->andReturn(self::ExternalAttendeeId);
        $feed->shouldReceive('getAttendeeByQRCode')->andReturn(['id' => self::ExternalAttendeeId]);
        $feed->shouldReceive('getAttendeeByEmail')->andReturn(['id' => self::ExternalAttendeeId]);

        $attendee_repository = Mockery::mock(ISummitAttendeeRepository::class);
        $attendee_repository->shouldReceive('getBySummitAndExternalId')->andReturn(null);
        $attendee_repository->shouldReceive('getBySummitAndEmail')->andReturn(null);

        $ingestion_service = Mockery::mock(IRegistrationIngestionService::class);
        $ingestion_service->shouldReceive('ingestExternalAttendee')->once()->andReturn($ingested_attendee);

        return new TicketFinderByExternalFeedStrategy
        (
            $ingestion_service,
            $feed,
            $attendee_repository,
            Mockery::mock(ISummitAttendeeTicketRepository::class),
            $summit,
            $ticket_criteria
        );
    }
}
