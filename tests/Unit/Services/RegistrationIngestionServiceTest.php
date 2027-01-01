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

use App\Jobs\Emails\Registration\ExternalIngestion\SuccessfulIIngestionEmail;
use App\Jobs\Emails\Registration\ExternalIngestion\UnsuccessfulIIngestionEmail;
use App\Jobs\IngestSummitExternalRegistrationData;
use App\Services\Apis\ExternalRegistrationFeeds\IExternalRegistrationFeed;
use App\Services\Apis\ExternalRegistrationFeeds\IExternalRegistrationFeedFactory;
use App\Services\Apis\ExternalRegistrationFeeds\IExternalRegistrationFeedResponse;
use App\Services\Model\IMemberService;
use App\Services\Model\IRegistrationIngestionService;
use App\Services\Utils\ILockManagerService;
use App\Models\Foundation\ExtraQuestions\ExtraQuestionTypeConstants;
use App\Models\Foundation\Summit\EmailFlows\SummitEmailEventFlowType;
use App\Models\Foundation\Summit\EmailFlows\SummitEmailFlowType;
use App\Models\Foundation\Summit\ISummitExternalScheduleFeedType;
use App\Models\Foundation\Summit\Registration\ISummitExternalRegistrationFeedType;
use Database\Seeders\SummitEmailFlowTypeSeeder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Bus;
use Mockery;
use models\exceptions\ValidationException;
use models\main\Member;
use models\summit\SummitAttendee;
use models\summit\SummitBadgeFeatureType;
use models\summit\SummitOrderExtraQuestionTypeConstants;
use Tests\AnotherDatabaseSession;
use Tests\InsertSummitTestData;
use Tests\ProtectedApiTestCase;

/**
 * The external registration feed ingestion next to other requests (an order reservation that holds
 * the summit row in shared mode, another ingestion that creates the same external order, buyer,
 * attendee member, extra question or badge feature first) and when the ingestion of one attendee fails.
 */
final class RegistrationIngestionServiceTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    use AnotherDatabaseSession;

    private const LockWaitTimeoutInSeconds = 2;

    private const ExternalOrderId = 'EXTERNAL-ORDER-1';

    private const ExternalAttendeeId = 'EXTERNAL-ATTENDEE-1';

    private const OtherExternalOrderId = 'EXTERNAL-ORDER-2';

    private const OtherExternalAttendeeId = 'EXTERNAL-ATTENDEE-2';

    private const OrderOwnerEmail = 'external.buyer@example.com';

    private const AttendeeEmail = 'external-attendee-1@example.com';

    private const IdpUserId = 880001;

    private const NewQuestionExternalId = 'NEW-QUESTION';

    private const NewBadgeFeature = 'NEW-FEATURE';

    private const ReportEmail = 'registration.ops@example.com';

    private const FeedFailure = 'the feed failed on its second page';

    /** runs once, when the ingestion asks the IDP for the owner of the order: after it looked the order up and before it writes */
    private $after_the_order_lookup = null;

    /** the users the IDP knows, by e-mail */
    private array $idp_users = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::insertSummitTestData();
        $this->openAnotherDatabaseSession();

        // the IDP is not called: it knows the users of $idp_users only. They are registered by the real service
        $real_member_service = App::make(IMemberService::class);
        $member_service = Mockery::mock(IMemberService::class);
        $member_service->shouldReceive('checkExternalUser')->andReturnUsing(function ($email) {
            if ($email === self::OrderOwnerEmail && !is_null($this->after_the_order_lookup)) {
                $hook = $this->after_the_order_lookup;
                $this->after_the_order_lookup = null;
                $hook();
            }
            return $this->idp_users[$email] ?? null;
        });
        $member_service->shouldReceive('registerExternalUser')->andReturnUsing(function ($user) use ($real_member_service) {
            return $real_member_service->registerExternalUser($user);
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
        self::clearSummitTestData();
        // the member another ingestion committed is not removed with the summit
        $this->other_session->delete('Member', ['ExternalUserId' => self::IdpUserId]);
        $this->closeAnotherDatabaseSession();
        Mockery::close();
        parent::tearDown();
    }

    public function testIngestionDoesNotWaitForASharedLockOnTheSummitRow(): void
    {
        // the lock the insert of an order holds on the summit through its foreign key
        $this->holdSharedLockOn('Summit', self::$summit->getId());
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

    public function testIngestionThatLosesTheRaceToRegisterTheBuyerUsesTheMemberOfTheWinner(): void
    {
        $winner_member_id = $this->anotherIngestionRegistersFirst(self::OrderOwnerEmail);

        $attendee = $this->ingest($this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId), $this->feed());

        $this->assertInstanceOf(SummitAttendee::class, $attendee);
        $this->assertEquals(1, $this->countRows('Member', 'ExternalUserId = ?', [self::IdpUserId]));
        $this->assertEquals(1, $this->countOrders(self::ExternalOrderId));
        $this->assertEquals($winner_member_id(), $this->other_session->fetchOne(
            'SELECT OwnerID FROM SummitOrder WHERE SummitID = ? AND ExternalId = ?',
            [self::$summit->getId(), self::ExternalOrderId]
        ));
    }

    public function testIngestionThatLosesTheRaceToRegisterTheAttendeeUsesTheMemberOfTheWinner(): void
    {
        $winner_member_id = $this->anotherIngestionRegistersFirst(self::AttendeeEmail);

        $attendee = $this->ingest($this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId), $this->feed());

        $this->assertInstanceOf(SummitAttendee::class, $attendee);
        $this->assertEquals(1, $this->countRows('Member', 'ExternalUserId = ?', [self::IdpUserId]));
        $this->assertEquals($winner_member_id(), $attendee->getMemberId());
    }

    public function testIngestionThatCreatesAQuestionAndABadgeFeatureDoesNotWaitForASharedLockOnTheSummitRow(): void
    {
        // the lock the insert of an order holds on the summit through its foreign key
        $this->holdSharedLockOn('Summit', self::$summit->getId());
        self::$em->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::LockWaitTimeoutInSeconds);
        $feed = $this->feed();
        $feed->shouldReceive('shouldCreateExtraQuestions')->andReturn(true);

        $attendee = $this->ingest($this->externalAttendeeWithANewQuestionAndANewBadgeFeature(), $feed);

        $this->assertInstanceOf(SummitAttendee::class, $attendee);
        $this->assertEquals(1, $this->countQuestions(self::NewQuestionExternalId));
        $this->assertEquals(1, $this->countBadgeFeatures(self::NewBadgeFeature));
    }

    public function testIngestionThatLosesTheRaceForANewExtraQuestionUsesTheQuestionOfTheWinner(): void
    {
        // as in a worker that starts: the summit comes from the database and its questions are looked up there
        self::$em->clear();

        $this->assertTheQuestionAnotherIngestionCreatesFirstIsUsed();
    }

    public function testIngestionThatHoldsTheQuestionsInMemoryAndLosesTheRaceUsesTheQuestionOfTheWinner(): void
    {
        // as in a worker that already ingested attendees of this summit: its questions are in memory,
        // and the one another ingestion commits now is not among them
        self::$summit->getOrderExtraQuestions()->toArray();

        $this->assertTheQuestionAnotherIngestionCreatesFirstIsUsed();
    }

    public function testIngestionThatLosesTheRaceForANewBadgeFeatureUsesTheFeatureOfTheWinner(): void
    {
        $winner_feature_id = null;
        // another ingestion commits the same badge feature after this one looked it up and did not find it
        $this->beforeStoringA(SummitBadgeFeatureType::class, function () use (&$winner_feature_id) {
            $this->other_session->insert('SummitBadgeFeatureType', [
                'ClassName' => 'SummitBadgeFeatureType',
                'Created' => '2026-01-01 00:00:00',
                'LastEdited' => '2026-01-01 00:00:00',
                'Name' => self::NewBadgeFeature,
                'SummitID' => self::$summit->getId(),
            ]);
            $winner_feature_id = intval($this->other_session->lastInsertId());
        });
        $external_attendee = $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId);
        $external_attendee['profile']['badge_feature'] = self::NewBadgeFeature;

        $attendee = $this->ingest($external_attendee, $this->feed());

        $this->assertNotNull($winner_feature_id, 'the other ingestion did not run');
        $this->assertInstanceOf(SummitAttendee::class, $attendee);
        $this->assertEquals(1, $this->countBadgeFeatures(self::NewBadgeFeature));
        $this->assertEquals(1, $this->countRows(
            'SummitAttendeeBadge_Features f INNER JOIN SummitAttendeeBadge b ON b.ID = f.SummitAttendeeBadgeID'
            . ' INNER JOIN SummitAttendeeTicket t ON t.ID = b.TicketID',
            't.OwnerID = ? AND f.SummitBadgeFeatureTypeID = ?',
            [$attendee->getId(), $winner_feature_id]
        ));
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

        $failed_attendees = $this->ingestionServiceFor($feed)->ingestSummit(self::$summit);

        $this->assertSame(1, $failed_attendees);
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

        $failed_attendees = $this->ingestionServiceFor($feed)->ingestSummit(self::$summit);

        $this->assertSame(0, $failed_attendees);
        $this->assertEquals(1, $this->countOrders(self::ExternalOrderId));
        $this->assertEquals(1, $this->countOrders(self::OtherExternalOrderId));
        $this->assertNotNull($this->lastIngestDate());
        $this->assertNotSame($former_date, $this->lastIngestDate());
    }

    public function testIngestionJobReportsTheAttendeesThatCouldNotBeIngested(): void
    {
        Bus::fake([SuccessfulIIngestionEmail::class, UnsuccessfulIIngestionEmail::class]);
        $this->registerTheIngestionEmailEvents();
        $feed = $this->feedThatFailsOnAnAnswer();
        $feed->shouldReceive('getAttendees')->andReturn($this->feedPage([
            $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId, true),
            $this->externalAttendee(self::OtherExternalAttendeeId, self::OtherExternalOrderId),
        ]));
        $this->ingestionServiceFor($feed);

        App::call([new IngestSummitExternalRegistrationData(self::$summit->getId(), self::ReportEmail), 'handle']);

        Bus::assertDispatched(UnsuccessfulIIngestionEmail::class, 1);
        Bus::assertNotDispatched(SuccessfulIIngestionEmail::class);
    }

    public function testIngestionJobReportsASuccessfulIngestion(): void
    {
        Bus::fake([SuccessfulIIngestionEmail::class, UnsuccessfulIIngestionEmail::class]);
        $this->registerTheIngestionEmailEvents();
        $feed = $this->feed();
        $feed->shouldReceive('getAttendees')->andReturn($this->feedPage([
            $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId),
        ]));
        $this->ingestionServiceFor($feed);

        App::call([new IngestSummitExternalRegistrationData(self::$summit->getId(), self::ReportEmail), 'handle']);

        Bus::assertDispatched(SuccessfulIIngestionEmail::class, 1);
        Bus::assertNotDispatched(UnsuccessfulIIngestionEmail::class);
    }

    public function testSummitIngestionReportsAFeedThatFails(): void
    {
        $former_date = $this->lastIngestDate();
        $feed = $this->failOnTheSecondPage($this->feedThatFailsOnAnAnswer(), [
            $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId, true),
            $this->externalAttendee(self::OtherExternalAttendeeId, self::OtherExternalOrderId),
        ]);

        $failure = null;
        try {
            $this->ingestionServiceFor($feed)->ingestSummit(self::$summit);
        } catch (\Exception $ex) {
            $failure = $ex;
        }

        $this->assertNotNull($failure, 'the failure of the feed was not reported');
        $this->assertEquals(self::FeedFailure, $failure->getMessage());
        // the attendees of the page before the failure stay ingested ...
        $this->assertEquals(1, $this->countOrders(self::OtherExternalOrderId));
        // ... and the next run asks the feed for the same period again
        $this->assertSame($former_date, $this->lastIngestDate());
    }

    public function testIngestionJobReportsAFeedThatFails(): void
    {
        $this->assertTheJobReportsAFailureFor($this->failOnTheSecondPage($this->feed(), [
            $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId),
        ]));
    }

    public function testIngestionJobReportsAFeedThatFailsAfterAnAttendeeCouldNotBeIngested(): void
    {
        $this->assertTheJobReportsAFailureFor($this->failOnTheSecondPage($this->feedThatFailsOnAnAnswer(), [
            $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId, true),
        ]));
    }

    public function testIngestionOfAllSummitsGoesOnAfterAFeedThatFails(): void
    {
        // what the repository asks of a summit to ingest it
        foreach ([self::$summit, self::$summit2] as $summit) {
            $summit->setApiFeedType(ISummitExternalScheduleFeedType::NoneType);
            $summit->setExternalRegistrationFeedType(ISummitExternalRegistrationFeedType::Samsung);
            $summit->setExternalRegistrationFeedApiKey('AN-API-KEY');
            $summit->setExternalSummitId('AN-EXTERNAL-SUMMIT');
        }
        self::$em->flush();

        $asked_summits = [];
        $feed_factory = Mockery::mock(IExternalRegistrationFeedFactory::class);
        $feed_factory->shouldReceive('build')->andReturnUsing(function ($summit) use (&$asked_summits) {
            $asked_summits[] = $summit->getId();
            throw new \RuntimeException(self::FeedFailure);
        });
        $this->app->singleton(IExternalRegistrationFeedFactory::class, function () use ($feed_factory) {
            return $feed_factory;
        });

        App::make(IRegistrationIngestionService::class)->ingestAllSummits();

        $this->assertContains(self::$summit->getId(), $asked_summits);
        $this->assertContains(self::$summit2->getId(), $asked_summits);
    }

    public function testSummitIngestionDoesNotStartWhileAnotherOneOfTheSameSummitRuns(): void
    {
        $feed = $this->feed();
        $feed->shouldNotReceive('getAttendees');
        $service = $this->ingestionServiceFor($feed);
        $end_the_other_ingestion = $this->anotherIngestionOfTheSummitRuns();

        try {
            $service->ingestSummit(self::$summit);
            $this->fail('the ingestion started');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('already running', $ex->getMessage());
        } finally {
            $end_the_other_ingestion();
        }
    }

    public function testIngestionJobReportsAnIngestionOfTheSameSummitThatIsAlreadyRunning(): void
    {
        $feed = $this->feed();
        $feed->shouldReceive('getAttendees')->andReturn($this->feedPage([
            $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId),
        ]));
        $end_the_other_ingestion = $this->anotherIngestionOfTheSummitRuns();

        try {
            $this->assertTheJobReportsAFailureFor($feed);
            $this->assertEquals(0, $this->countOrders(self::ExternalOrderId));
        } finally {
            $end_the_other_ingestion();
        }
    }

    public function testSummitIngestionLetsTheNextOneRunAfterItsFeedFails(): void
    {
        $asks = 0;
        $feed = $this->feed();
        $feed->shouldReceive('getAttendees')->andReturnUsing(function () use (&$asks) {
            if (++$asks == 1) throw new \RuntimeException(self::FeedFailure);
            return $this->feedPage([$this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId)]);
        });
        $service = $this->ingestionServiceFor($feed);

        try {
            $service->ingestSummit(self::$summit);
            $this->fail('the feed did not fail');
        } catch (\RuntimeException $ex) {
            $this->assertEquals(self::FeedFailure, $ex->getMessage());
        }

        $this->assertSame(0, $service->ingestSummit(self::$summit));
        $this->assertEquals(1, $this->countOrders(self::ExternalOrderId));
    }

    /**
     * Another worker is ingesting this summit.
     *
     * @return callable ends that ingestion
     */
    private function anotherIngestionOfTheSummitRuns(): callable
    {
        $lock_service = App::make(ILockManagerService::class);
        $lock_name = sprintf(IRegistrationIngestionService::SummitIngestionLock, self::$summit->getId());
        $lock_token = $lock_service->acquireLock($lock_name, 60);

        return function () use ($lock_service, $lock_name, $lock_token) {
            $lock_service->releaseLock($lock_name, $lock_token);
        };
    }

    /**
     * @param IExternalRegistrationFeed|\Mockery\MockInterface $feed
     */
    private function assertTheJobReportsAFailureFor($feed): void
    {
        Bus::fake([SuccessfulIIngestionEmail::class, UnsuccessfulIIngestionEmail::class]);
        $this->registerTheIngestionEmailEvents();
        $this->ingestionServiceFor($feed);

        App::call([new IngestSummitExternalRegistrationData(self::$summit->getId(), self::ReportEmail), 'handle']);

        Bus::assertDispatched(UnsuccessfulIIngestionEmail::class, 1);
        Bus::assertNotDispatched(SuccessfulIIngestionEmail::class);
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

    /**
     * The feed gives one page with these attendees and breaks when it is asked for the next one.
     * @param IExternalRegistrationFeed|\Mockery\MockInterface $feed
     * @return IExternalRegistrationFeed|\Mockery\MockInterface
     */
    private function failOnTheSecondPage($feed, array $external_attendees)
    {
        $feed->shouldReceive('getAttendees')->andReturnUsing(function ($page) use ($external_attendees) {
            if ($page > 1) throw new \RuntimeException(self::FeedFailure);
            return $this->feedPage($external_attendees, true);
        });
        return $feed;
    }

    private function feedPage(array $external_attendees, bool $has_more_items = false): IExternalRegistrationFeedResponse
    {
        return new class($external_attendees, $has_more_items) extends \ArrayIterator implements IExternalRegistrationFeedResponse {
            public function __construct(array $external_attendees, private bool $has_more_items)
            {
                parent::__construct($external_attendees);
            }

            public function hasData(): bool
            {
                return $this->count() > 0;
            }

            public function hasMoreItems(): bool
            {
                return $this->has_more_items;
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

    private function externalAttendeeWithANewQuestionAndANewBadgeFeature(): array
    {
        $external_attendee = $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId);
        $external_attendee['answers'] = [['question_id' => self::NewQuestionExternalId, 'answer' => 'an answer']];
        $external_attendee['profile']['badge_feature'] = self::NewBadgeFeature;

        return $external_attendee;
    }

    /**
     * Another ingestion commits a question right after this one looked it up and did not find it. This one
     * has to end with its answer on that question, and the summit with one question of that external id.
     */
    private function assertTheQuestionAnotherIngestionCreatesFirstIsUsed(): void
    {
        $winner_question_id = null;
        $feed = $this->feed();
        // the feed is asked right after the lookup that did not find the question
        $feed->shouldReceive('shouldCreateExtraQuestions')->andReturnUsing(function () use (&$winner_question_id) {
            if (is_null($winner_question_id)) {
                $this->other_session->insert('ExtraQuestionType', [
                    'ClassName' => 'SummitOrderExtraQuestionType',
                    'Created' => '2026-01-01 00:00:00',
                    'LastEdited' => '2026-01-01 00:00:00',
                    'Name' => self::NewQuestionExternalId,
                    'Type' => ExtraQuestionTypeConstants::TextQuestionType,
                    'Label' => self::NewQuestionExternalId,
                ]);
                $winner_question_id = intval($this->other_session->lastInsertId());
                $this->other_session->insert('SummitOrderExtraQuestionType', [
                    'ID' => $winner_question_id,
                    '`Usage`' => SummitOrderExtraQuestionTypeConstants::TicketQuestionUsage,
                    'Printable' => 1,
                    'ExternalId' => self::NewQuestionExternalId,
                    'SummitID' => self::$summit->getId(),
                ]);
            }
            return true;
        });
        $external_attendee = $this->externalAttendee(self::ExternalAttendeeId, self::ExternalOrderId);
        $external_attendee['answers'] = [['question_id' => self::NewQuestionExternalId, 'answer' => 'an answer']];

        $attendee = $this->ingest($external_attendee, $feed);

        $this->assertNotNull($winner_question_id, 'the other ingestion did not run');
        $this->assertInstanceOf(SummitAttendee::class, $attendee);
        $this->assertEquals(1, $this->countQuestions(self::NewQuestionExternalId));
        $this->assertEquals(1, $this->countRows(
            'ExtraQuestionAnswer a INNER JOIN SummitOrderExtraQuestionAnswer s ON s.ID = a.ID',
            's.SummitAttendeeID = ? AND a.QuestionID = ?',
            [$attendee->getId(), $winner_question_id]
        ));
    }

    /**
     * The IDP knows the user of this e-mail and no member exists for it yet. Another ingestion commits that
     * member after this one looked it up and did not find it, and before this one stores its own.
     *
     * @return callable gives the id of the member the other ingestion stored
     */
    private function anotherIngestionRegistersFirst(string $email): callable
    {
        $this->idp_users[$email] = [
            'id' => self::IdpUserId,
            'email' => $email,
            'first_name' => 'External',
            'last_name' => 'User',
            'active' => true,
            'email_verified' => true,
        ];

        $winner_member_id = null;
        $this->beforeStoringA(Member::class, function () use ($email, &$winner_member_id) {
            $this->other_session->insert('Member', [
                'ClassName' => 'Member',
                'Email' => $email,
                'ExternalUserId' => self::IdpUserId,
                'FirstName' => 'External',
                'Surname' => 'User',
            ]);
            $winner_member_id = intval($this->other_session->lastInsertId());
        });

        return function () use (&$winner_member_id) {
            $this->assertNotNull($winner_member_id, 'the other ingestion did not run');
            return $winner_member_id;
        };
    }

    /**
     * The result mails of the ingestion job cannot be built without their e-mail event types. A deployed
     * database gets them from a migration; the seed of this suite does not create them.
     */
    private function registerTheIngestionEmailEvents(): void
    {
        $event_types = self::$em->getRepository(SummitEmailEventFlowType::class);
        $flow = self::$em->getRepository(SummitEmailFlowType::class)->findOneBy(['name' => 'Registration']);
        $this->assertNotNull($flow, 'the "Registration" e-mail flow must already be seeded');

        foreach ([SuccessfulIIngestionEmail::class, UnsuccessfulIIngestionEmail::class] as $email) {
            if (!is_null($event_types->findOneBy(['slug' => $email::EVENT_SLUG]))) continue;
            SummitEmailFlowTypeSeeder::createEventsTypes([[
                'name' => $email::EVENT_NAME,
                'slug' => $email::EVENT_SLUG,
                'default_email_template' => $email::DEFAULT_TEMPLATE,
            ]], $flow);
        }
        self::$em->persist($flow);
        self::$em->flush();
    }

    private function countOrders(string $external_order_id): int
    {
        return $this->countRows('SummitOrder', 'SummitID = ? AND ExternalId = ?', [self::$summit->getId(), $external_order_id]);
    }

    private function countQuestions(string $external_id): int
    {
        return $this->countRows('SummitOrderExtraQuestionType', 'SummitID = ? AND ExternalId = ?', [self::$summit->getId(), $external_id]);
    }

    private function countBadgeFeatures(string $name): int
    {
        return $this->countRows('SummitBadgeFeatureType', 'SummitID = ? AND Name = ?', [self::$summit->getId(), $name]);
    }

    private function countRows(string $table, string $where, array $params): int
    {
        return intval($this->other_session->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params));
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
