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
use App\Services\Apis\ExternalRegistrationFeeds\IExternalRegistrationFeedFactory;
use App\Services\Apis\ExternalRegistrationFeeds\IExternalRegistrationFeedResponse;
use App\Services\Model\IMemberService;
use App\Services\Model\IRegistrationIngestionService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Illuminate\Support\Facades\App;
use Mockery;
use models\summit\SummitAttendee;
use Tests\InsertSummitTestData;
use Tests\ProtectedApiTestCase;

/**
 * The external registration feed ingestion next to other requests (an order reservation that holds
 * the summit row in shared mode, another ingestion that creates the same external order first) and
 * when the ingestion of one attendee fails.
 */
final class RegistrationIngestionServiceTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    private const LockWaitTimeoutInSeconds = 2;

    private const ExternalOrderId = 'EXTERNAL-ORDER-1';

    private const ExternalAttendeeId = 'EXTERNAL-ATTENDEE-1';

    private const OtherExternalOrderId = 'EXTERNAL-ORDER-2';

    private const OtherExternalAttendeeId = 'EXTERNAL-ATTENDEE-2';

    private const OrderOwnerEmail = 'external.buyer@example.com';

    /** a second database session, standing for another request */
    private ?Connection $other_session = null;

    /** runs once, when the ingestion asks the IDP for the owner of the order: after it looked the order up and before it writes */
    private $after_the_order_lookup = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::insertSummitTestData();
        $this->other_session = DriverManager::getConnection(self::$em->getConnection()->getParams());

        $member_service = Mockery::mock(IMemberService::class);
        $member_service->shouldReceive('checkExternalUser')->andReturnUsing(function ($email) {
            if ($email === self::OrderOwnerEmail && !is_null($this->after_the_order_lookup)) {
                $hook = $this->after_the_order_lookup;
                $this->after_the_order_lookup = null;
                $hook();
            }
            return null;
        });
        $this->app->singleton(IMemberService::class, function () use ($member_service) {
            return $member_service;
        });
    }

    public function tearDown(): void
    {
        if ($this->other_session->isTransactionActive()) {
            $this->other_session->rollBack();
        }
        $this->other_session->close();
        self::clearSummitTestData();
        Mockery::close();
        parent::tearDown();
    }

    public function testIngestionDoesNotWaitForASharedLockOnTheSummitRow(): void
    {
        // the lock the insert of an order holds on the summit through its foreign key
        $this->other_session->beginTransaction();
        $this->other_session->executeQuery('SELECT ID FROM Summit WHERE ID = ? FOR SHARE', [self::$summit->getId()]);
        self::$em->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::LockWaitTimeoutInSeconds);

        $attendee = $this->ingest($this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId), $this->feed());

        $this->assertInstanceOf(SummitAttendee::class, $attendee);
        $this->assertEquals(1, $attendee->getTickets()->count());
        $this->assertEquals(1, $this->countOrders(self::ExternalOrderId));
    }

    public function testIngestionThatLosesTheRaceForANewExternalOrderUsesTheOrderOfTheWinner(): void
    {
        $winner_order_number = uniqid('WINNER_', true);
        // another ingestion commits the same external order after this one looked it up and did not find it
        $this->after_the_order_lookup = function () use ($winner_order_number) {
            $this->other_session->insert('SummitOrder', [
                'ClassName' => 'SummitOrder',
                'Number' => $winner_order_number,
                'ExternalId' => self::ExternalOrderId,
                'SummitID' => self::$summit->getId(),
            ]);
        };

        $attendee = $this->ingest($this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId), $this->feed());

        $this->assertNull($this->after_the_order_lookup, 'the other ingestion did not run');
        $this->assertInstanceOf(SummitAttendee::class, $attendee);
        $this->assertEquals(1, $this->countOrders(self::ExternalOrderId));
        $this->assertEquals(1, $attendee->getTickets()->count());
        $this->assertEquals($winner_order_number, $attendee->getFirstTicket()->getOrder()->getNumber());
    }

    public function testIngestionOfAnAttendeeThatFailsReturnsNull(): void
    {
        $attendee = $this->ingest
        (
            $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId, true),
            $this->feedThatFailsOnAnAnswer()
        );

        $this->assertNull($attendee);
        $this->assertEquals(0, $this->countOrders(self::ExternalOrderId));
    }

    public function testSummitIngestionKeepsTheLastIngestDateWhenAnAttendeeFails(): void
    {
        $former_date = $this->lastIngestDate();
        $feed = $this->feedThatFailsOnAnAnswer();
        $feed->shouldReceive('getAttendees')->andReturn($this->feedPage([
            $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId, true),
            $this->externalAttendee(self::OtherExternalAttendeeId, self::OtherExternalOrderId),
        ]));

        $this->ingestionServiceFor($feed)->ingestSummit(self::$summit);

        // the attendees after the one that failed are ingested ...
        $this->assertEquals(0, $this->countOrders(self::ExternalOrderId));
        $this->assertEquals(1, $this->countOrders(self::OtherExternalOrderId));
        // ... and the next run asks the feed for the same period again
        $this->assertSame($former_date, $this->lastIngestDate());
    }

    public function testSummitIngestionMarksTheLastIngestDateWhenEveryAttendeeIsIngested(): void
    {
        $former_date = $this->lastIngestDate();
        $feed = $this->feed();
        $feed->shouldReceive('getAttendees')->andReturn($this->feedPage([
            $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId),
            $this->externalAttendee(self::OtherExternalAttendeeId, self::OtherExternalOrderId),
        ]));

        $this->ingestionServiceFor($feed)->ingestSummit(self::$summit);

        $this->assertEquals(1, $this->countOrders(self::ExternalOrderId));
        $this->assertEquals(1, $this->countOrders(self::OtherExternalOrderId));
        $this->assertNotNull($this->lastIngestDate());
        $this->assertNotSame($former_date, $this->lastIngestDate());
    }

    /**
     * @return IExternalRegistrationFeed|\Mockery\MockInterface
     */
    private function feed()
    {
        $feed = Mockery::mock(IExternalRegistrationFeed::class);
        $feed->shouldReceive('shouldCreateExtraQuestions')->andReturn(false)->byDefault();
        return $feed;
    }

    /**
     * A feed that breaks the ingestion of the attendees whose answers name a question the summit does not have.
     * @return IExternalRegistrationFeed|\Mockery\MockInterface
     */
    private function feedThatFailsOnAnAnswer()
    {
        $feed = $this->feed();
        $feed->shouldReceive('shouldCreateExtraQuestions')->andThrow(new \RuntimeException('the feed failed'));
        return $feed;
    }

    private function feedPage(array $external_attendees): IExternalRegistrationFeedResponse
    {
        return new class($external_attendees) extends \ArrayIterator implements IExternalRegistrationFeedResponse {
            public function hasData(): bool
            {
                return $this->count() > 0;
            }

            public function hasMoreItems(): bool
            {
                return false;
            }

            public function pageCount(): int
            {
                return $this->count();
            }

            public function __toString(): string
            {
                return json_encode($this->getArrayCopy());
            }
        };
    }

    private function ingestionServiceFor($feed): IRegistrationIngestionService
    {
        $feed_factory = Mockery::mock(IExternalRegistrationFeedFactory::class);
        $feed_factory->shouldReceive('build')->andReturn($feed);
        $this->app->singleton(IExternalRegistrationFeedFactory::class, function () use ($feed_factory) {
            return $feed_factory;
        });

        return App::make(IRegistrationIngestionService::class);
    }

    private function ingest(array $external_attendee, $feed): ?SummitAttendee
    {
        return App::make(IRegistrationIngestionService::class)
            ->ingestExternalAttendee(self::$summit->getId(), 0, $external_attendee, $feed);
    }

    private function externalAttendee(string $attendee_id, string $order_id, bool $with_an_answer_to_an_unknown_question = false): array
    {
        $external_attendee = [
            'id' => $attendee_id,
            'profile' => [
                'id' => $attendee_id,
                'email' => strtolower($attendee_id) . '@example.com',
                'first_name' => 'External',
                'last_name' => 'Attendee',
                'company' => 'Example',
            ],
            'ticket_class' => ['id' => self::$default_ticket_type->getId()],
            'order' => [
                'id' => $order_id,
                'email' => self::OrderOwnerEmail,
                'first_name' => 'External',
                'last_name' => 'Buyer',
                'company' => 'Example',
            ],
        ];

        if ($with_an_answer_to_an_unknown_question) {
            $external_attendee['answers'] = [['question_id' => 'UNKNOWN-QUESTION', 'answer' => 'an answer']];
        }

        return $external_attendee;
    }

    private function countOrders(string $external_order_id): int
    {
        return intval($this->other_session->fetchOne(
            'SELECT COUNT(*) FROM SummitOrder WHERE SummitID = ? AND ExternalId = ?',
            [self::$summit->getId(), $external_order_id]
        ));
    }

    private function lastIngestDate(): ?string
    {
        $date = $this->other_session->fetchOne(
            'SELECT ExternalRegistrationFeedLastIngestDate FROM Summit WHERE ID = ?',
            [self::$summit->getId()]
        );

        return $date === false || is_null($date) ? null : strval($date);
    }
}
