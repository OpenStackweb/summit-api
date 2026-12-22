<?php namespace Tests;
/**
 * Copyright 2022 OpenStack Foundation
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

use App\Http\Utils\CSVExporter;
use App\Jobs\Emails\Registration\Reminders\SummitOrderReminderEmail;
use App\Jobs\Emails\Registration\Reminders\SummitTicketReminderEmail;
use App\Jobs\Emails\RevocationTicketEmail;
use App\Models\Foundation\ExtraQuestions\ExtraQuestionTypeConstants;
use App\Models\Foundation\ExtraQuestions\ExtraQuestionTypeValue;
use App\Models\Foundation\Main\IGroup;
use App\Models\Foundation\Summit\Registration\IBuildDefaultPaymentGatewayProfileStrategy;
use App\Models\Foundation\Summit\Repositories\ISummitAttendeeBadgePrintRuleRepository;
use App\Models\Foundation\Summit\Repositories\ISummitAttendeeBadgeRepository;
use App\Models\Foundation\Summit\Repositories\ISummitOrderRepository;
use App\Models\Foundation\Summit\Repositories\ISummitRefundRequestRepository;
use App\Services\FileSystem\IFileDownloadStrategy;
use App\Services\FileSystem\IFileUploadStrategy;
use App\Services\Model\ICompanyService;
use App\Services\Model\IMemberService;
use App\Services\Model\ISummitOrderService;
use App\Services\Model\ReserveOrderTask;
use App\Services\Model\Strategies\TicketFinder\ITicketFinderStrategyFactory;
use App\Services\Model\SummitOrderService;
use App\Services\Apis\CartAlreadyPaidException;
use App\Services\Apis\IPaymentGatewayAPI;
use App\Services\Utils\ILockManagerService;
use Doctrine\DBAL\Driver\PDO\Exception as PDODriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use LaravelDoctrine\ORM\Facades\EntityManager;
use libs\utils\ITransactionService;
use Mockery;
use LaravelDoctrine\ORM\Facades\Registry;
use models\main\Member;
use models\summit\DomainAuthorizedSummitRegistrationDiscountCode;
use models\utils\SilverstripeBaseModel;
use services\model\ISummitAttendeeCheckInLogService;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use models\main\ICompanyRepository;
use models\main\IMemberRepository;
use models\main\ITagRepository;
use App\Models\Foundation\Summit\PromoCodes\PromoCodesConstants;
use models\summit\SpeakersRegistrationDiscountCode;
use models\summit\IOrderConstants;
use models\summit\SummitRegistrationDiscountCode;
use models\summit\SummitRegistrationPromoCode;
use models\summit\PresentationSpeaker;
use models\summit\ISummitAttendeeRepository;
use models\summit\ISummitAttendeeTicketRepository;
use models\summit\ISummitRegistrationPromoCodeRepository;
use models\summit\ISummitRepository;
use models\summit\ISummitTicketTypeRepository;
use models\summit\PaymentGatewayProfile;
use models\summit\Summit;
use models\summit\SummitAttendee;
use models\summit\SummitAttendeeBadge;
use models\summit\SummitAttendeeTicket;
use models\summit\SummitBadgeFeatureType;
use models\summit\SummitBadgeType;
use models\summit\SummitOrder;
use models\summit\SummitOrderExtraQuestionAnswer;
use models\summit\SummitOrderExtraQuestionType;
use models\summit\SummitOrderExtraQuestionTypeConstants;
use models\summit\SummitTicketType;
use ModelSerializers\SerializerRegistry;

/**
 * Class SummitOrderServiceTest
 */
final class SummitOrderServiceTest extends BrowserKitTestCase
{
    use InsertSummitTestData;

    use InsertMemberTestData;

    protected function setUp(): void
    {
        parent::setUp();
        self::insertMemberTestData(IGroup::FoundationMembers);
        self::$defaultMember = self::$member;
        self::insertSummitTestData();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        self::clearMemberTestData();
        parent::tearDown();
        Mockery::close();
    }

    public function testSendReminderOrdersEmail(){

        Queue::fake();

        $service = App::make(ISummitOrderService::class);

        list ($sent_orders_qty, $sent_tickets_qty) = $service->processSummitOrderReminders(self::$summit);

        $this->assertEquals(5, $sent_orders_qty);
        $this->assertEquals(1, $sent_tickets_qty);
        Queue::assertPushed(SummitOrderReminderEmail::class);
        Queue::assertPushed(SummitTicketReminderEmail::class);
    }

    public function testProcessSummitOrderRemindersReturnsEmptyIfSummitEnded()
    {
        $summit = Mockery::mock(Summit::class);
        $summit->shouldReceive('getId')->andReturn(123);
        $summit->shouldReceive('isEnded')->andReturn(true);

        $service = App::make(ISummitOrderService::class);

        $result = $service->processSummitOrderReminders($summit);

        $this->assertEquals([0, 0], $result);
    }

    public function testProcessSummitOrderRemindersSendsReminders()
    {
        Queue::fake();

        $ticket_type_repository = Mockery::mock(ISummitTicketTypeRepository::class);
        $member_repository = Mockery::mock(IMemberRepository::class);
        $promo_code_repository = Mockery::mock(ISummitRegistrationPromoCodeRepository::class);
        $attendee_repository = Mockery::mock(ISummitAttendeeRepository::class);
        $order_repository = Mockery::mock(ISummitOrderRepository::class);
        $ticket_repository = Mockery::mock(ISummitAttendeeTicketRepository::class);
        $badge_repository = Mockery::mock(ISummitAttendeeBadgeRepository::class);
        $summit_repository = Mockery::mock(ISummitRepository::class);
        $print_rules_repository = Mockery::mock(ISummitAttendeeBadgePrintRuleRepository::class);
        $member_service = Mockery::mock(IMemberService::class);
        $default_payment_gateway_strategy = Mockery::mock(IBuildDefaultPaymentGatewayProfileStrategy::class);
        $upload_strategy = Mockery::mock(IFileUploadStrategy::class);
        $download_strategy = Mockery::mock(IFileDownloadStrategy::class);
        $company_repository = Mockery::mock(ICompanyRepository::class);
        $tags_repository = Mockery::mock(ITagRepository::class);
        $refund_request_repository = Mockery::mock(ISummitRefundRequestRepository::class)->makePartial();
        $company_service = Mockery::mock(ICompanyService::class);
        $ticket_finder_strategy_factory = Mockery::mock(ITicketFinderStrategyFactory::class);
        $member_reservation_repository = Mockery::mock(\models\summit\ISummitPromoCodeMemberReservationRepository::class);
        $tx_service = Mockery::mock(ITransactionService::class);
        $lock_service = Mockery::mock(ILockManagerService::class);

        $summit = Mockery::mock(Summit::class);
        $summit->shouldReceive('getId')->andReturn(1)->atLeast()->once();
        $summit->shouldReceive('isEnded')->andReturn(false)->atLeast()->once();
        $summit->shouldReceive('getRegistrationReminderEmailDaysInterval')->andReturn(3)->atLeast()->once();
        $summit->shouldReceive('getReassignTicketTillDateLocal')->andReturn(new \DateTime('10 days'))->atLeast()->once();
        $summit->shouldReceive("getSupportEmail")->andReturn("summit@test.com");
        $summit->shouldReceive("getVirtualSiteOAuth2ClientId")->andReturn("123");
        $summit->shouldReceive("getMarketingSiteOAuth2ClientId")->andReturn("123");
        $summit->shouldReceive("getMarketingSiteOauth2ClientScopes")->andReturn("scope");
        $summit->shouldReceive("getEmailIdentifierPerEmailEventFlowSlug")->andReturn("TEMPLATE_ID");
        $summit->shouldReceive("getName")->andReturn("TEST SUMMIT");
        $summit->shouldReceive('getLogoUrl')->andReturn('https://example.com/logo.png');
        $summit->shouldReceive('getVirtualSiteUrl')->andReturn('https://virtual.example.com');
        $summit->shouldReceive('getMarketingSiteUrl')->andReturn('https://marketing.example.com');
        $summit->shouldReceive('getLocalBeginDate')->andReturn(new \DateTime('2025-09-01'));
        $summit->shouldReceive('getDatesLabel')->andReturn('September 1-5, 2025');
        $summit->shouldReceive('getScheduleDefaultPageUrl')->andReturn('https://schedule.example.com');
        $summit->shouldReceive('getLink')->andReturn('https://summit.example.com');
        $summit->shouldReceive('getRegistrationLink')->andReturn('https://register.example.com');
        $summit->shouldReceive("getMainVenues")->andReturn([]);

        $ticket_type = Mockery::mock(SummitTicketType::class);
        $ticket_type->shouldReceive("getName")->andReturn("TICKET TYPE 1");

        $order = Mockery::mock(SummitOrder::class);
        $order->shouldReceive('getId')->andReturn(100)->atLeast()->once();

        $order->shouldReceive('getSummit')->andReturn($summit);
        $order->shouldReceive('isPaid')->andReturn(true);
        $order->shouldReceive('getOwnerEmail')->andReturn('foo@example.org');
        $order->shouldReceive('getLastReminderEmailSentDate')->andReturn(new \DateTime('-10 days'));
        $order->shouldReceive('updateLastReminderEmailSentDate')->once();
        $order->shouldReceive("getOwnerFullName")->andReturn('John Doe');
        $order->shouldReceive("getOwnerCompanyName")->andReturn('FNTECH');

        $attendee = Mockery::mock(SummitAttendee::class);
        $attendee->shouldReceive('isComplete')->andReturn(false);
        $attendee->shouldReceive('getLastReminderEmailSentDate')->andReturn(new \DateTime('-10 days'));
        $attendee->shouldReceive('updateLastReminderEmailSentDate')->once();
        $attendee->shouldReceive('getSummit')->andReturn($summit);
        $attendee->shouldReceive("getFirstName")->andReturn('John');
        $attendee->shouldReceive("getSurname")->andReturn('Doe');
        $attendee->shouldReceive("getCompanyName")->andReturn('FNTECH');
        $attendee->shouldReceive("getEmail")->andReturn('john@doe.com');
        $attendee->shouldReceive("getFullName")->andReturn('John Doe');
        $attendee->shouldReceive("needToFillDetails")->andReturn(true);

        $ticket = Mockery::mock(SummitAttendeeTicket::class);
        $ticket->shouldReceive('getId')->andReturn(200);
        $ticket->shouldReceive('isActive')->andReturn(true);
        $ticket->shouldReceive('hasOwner')->andReturn(true);
        $ticket->shouldReceive('isPaid')->andReturn(true);
        $ticket->shouldReceive('hasTicketType')->andReturn(true);
        $ticket->shouldReceive('getOwner')->andReturn($attendee);
        $ticket->shouldReceive('generateHash')->once();
        $ticket->shouldReceive('getOrder')->andReturn($order);
        $ticket->shouldReceive("getNumber")->andReturn("TICKET_NUMBER1");
        $ticket->shouldReceive("getTicketType")->andReturn($ticket_type);
        $ticket->shouldReceive("getFinalAmount")->andReturn(0.0);
        $ticket->shouldReceive("getCurrency")->andReturn("USD");
        $ticket->shouldReceive("getCurrencySymbol")->andReturn("$");
        $ticket->shouldReceive("hasPromoCode")->andReturn(false);

        $ticket2 = Mockery::mock(SummitAttendeeTicket::class);
        $ticket2->shouldReceive('getId')->andReturn(201);
        $ticket2->shouldReceive('isActive')->andReturn(true);
        $ticket2->shouldReceive('hasOwner')->andReturn(false);
        $ticket2->shouldReceive('isPaid')->andReturn(true);
        $ticket2->shouldReceive('hasTicketType')->andReturn(true);
        $ticket2->shouldReceive('getOwner')->andReturn(null);
        $ticket2->shouldReceive('getOrder')->andReturn($order);
        $ticket2->shouldReceive("getNumber")->andReturn("TICKET_NUMBER2");
        $ticket2->shouldReceive("getTicketType")->andReturn($ticket_type);
        $ticket2->shouldReceive("getFinalAmount")->andReturn(0.0);
        $ticket2->shouldReceive("getCurrency")->andReturn("USD");
        $ticket2->shouldReceive("getCurrencySymbol")->andReturn("$");
        $ticket2->shouldReceive("hasPromoCode")->andReturn(false);

        $order->shouldReceive('getTickets')->andReturn(new \Doctrine\Common\Collections\ArrayCollection([$ticket, $ticket2]));

        $tx_service->shouldReceive('transaction')->andReturnUsing(function ($callback) {
            return $callback();
        });

        $order_repository->shouldReceive('getAllOrderIdsThatNeedsEmailActionReminder')->andReturn([100], []);
        $order_repository->shouldReceive('getById')->andReturn($order);
        $ticket_repository->shouldReceive('getAllTicketsIdsByOrder')->andReturn([200, 201], []);
        $ticket_repository->shouldReceive('getById')->with(200)->andReturn($ticket);
        $ticket_repository->shouldReceive('getById')->with(201)->andReturn($ticket2);
        $summit_repository->shouldReceive("getByIdRefreshed")->andReturn($summit);
        $this->app->instance(ISummitRepository::class, $summit_repository);

        $service = new SummitOrderService(
            $ticket_type_repository,
            $member_repository,
            $promo_code_repository,
            $member_reservation_repository,
            $attendee_repository,
            $order_repository,
            $ticket_repository,
            $badge_repository,
            $summit_repository,
            $print_rules_repository,
            $member_service,
            $default_payment_gateway_strategy,
            $upload_strategy,
            $download_strategy,
            $company_repository,
            $tags_repository,
            $refund_request_repository,
            $company_service,
            $ticket_finder_strategy_factory,
            $tx_service,
            $lock_service,
            Mockery::mock(ISummitAttendeeCheckInLogService::class)
        );

        $result = $service->processSummitOrderReminders($summit);

        $this->assertEquals([1, 1], $result);

        Queue::assertPushed(SummitOrderReminderEmail::class);
        Queue::assertPushed(SummitTicketReminderEmail::class);
    }

    public function testAutoAssignPrePaidTicket() {

        $this->markTestSkipped('broken test.');
        $order = self::$summit->getOrders()[0];
        $owner = $order->getOwner();

        $service = App::make(ISummitOrderService::class);

        $payload = [
            "owner_email"      => $owner->getEmail(),
            "owner_first_name" => $owner->getFirstName(),
            "owner_last_name"  => $owner->getLastName(),
            "owner_company"    => $owner->getCompany(),
            "tickets" => [
                [
                    "type_id"    => self::$summit->getTicketTypes()[0]->getId(),
                    "promo_code" => self::$default_prepaid_discount_code->getCode()
                ],
            ]
        ];

        $order = $service->reserve($owner, self::$summit, $payload);
        $this->assertNotNull($order);
    }

    public function testAutoAssignPrePaidTicketWithoutAvailableTickets() {

        $this->markTestSkipped('broken test.');
        $order = self::$summit->getOrders()[0];
        $owner = $order->getOwner();

        self::$default_prepaid_discount_code->clearTickets();
        self::$em->persist(self::$default_prepaid_discount_code);
        self::$em->flush();

        $service = App::make(ISummitOrderService::class);

        $payload = [
            "owner_email"      => $owner->getEmail(),
            "owner_first_name" => $owner->getFirstName(),
            "owner_last_name"  => $owner->getLastName(),
            "owner_company"    => $owner->getCompany(),
            "tickets" => [
                [
                    "type_id"    => self::$summit->getTicketTypes()[0]->getId(),
                    "promo_code" => self::$default_prepaid_discount_code->getCode()
                ],
            ]
        ];

        try {
            $service->reserve($owner, self::$summit, $payload);
        } catch (Exception $ex) {
            $this->assertInstanceOf(ValidationException::class, $ex);
            $this->assertTrue(str_starts_with($ex->getMessage(), 'No more available PrePaid Tickets for Promo Code'));
        }
    }

    public function testAutoAssignDifferentPrePaidTicketsUntilEmpty() {

        $this->markTestSkipped('broken test.');
        $summit_repository = EntityManager::getRepository(Summit::class);
        $pc_repository = EntityManager::getRepository(SummitRegistrationPromoCode::class);
        self::$summit = $summit_repository->find(3800);
        self::$default_prepaid_discount_code = $pc_repository->find(488);



        $order1 = self::$summit->getOrders()[0];
        $ticket1 = $order1->getTickets()[0];
        $owner1 = $order1->getOwner();
        $ticket_type1 = $ticket1->getTicketType();

        $service = App::make(ISummitOrderService::class);

        $payload1 = [
            "owner_email"      => $owner1->getEmail(),
            "owner_first_name" => $owner1->getFirstName(),
            "owner_last_name"  => $owner1->getLastName(),
            "owner_company"    => $owner1->getCompany(),
            "tickets" => [
                [
                    "type_id"    => $ticket_type1->getId(),
                    "promo_code" => self::$default_prepaid_discount_code->getCode()
                ],
            ]
        ];

        $order2 = self::$summit->getOrders()[1];
        $ticket2 = $order2->getTickets()[0];
        $owner2 = $order2->getOwner();
        $ticket_type2 = $ticket2->getTicketType();

        $payload2 = [
            "owner_email"      => $owner2->getEmail(),
            "owner_first_name" => $owner2->getFirstName(),
            "owner_last_name"  => $owner2->getLastName(),
            "owner_company"    => $owner2->getCompany(),
            "tickets" => [
                [
                    "type_id"    => $ticket_type2->getId(),
                    "promo_code" => self::$default_prepaid_discount_code->getCode()
                ],
            ]
        ];

        self::$default_prepaid_discount_code->clearTickets();
        self::$em->persist(self::$default_prepaid_discount_code);

        self::$default_prepaid_discount_code->addTicket($ticket1);
        self::$default_prepaid_discount_code->addTicket($ticket2);
        self::$em->flush();

        try {
            $order1 = $service->reserve($owner1, self::$summit, $payload1);
            $order2 = $service->reserve($owner2, self::$summit, $payload2);

            $this->assertTrue($order1->getTickets()->first()->getId() != $order2->getTickets()->first()->getId());

            $service->reserve($owner1, self::$summit, $payload1);
        } catch (Exception $ex) {
            $this->assertInstanceOf(ValidationException::class, $ex);
            $this->assertTrue(str_starts_with($ex->getMessage(), 'No more available PrePaid Tickets for Promo Code'));
        }
    }

    public function testAutoAssignPrePaidTicketUsesTicketLevelAttendeeData() {

        // Fixture registration window starts tomorrow (see InsertSummitTestData);
        // open it now so this test isn't blocked by an unrelated precondition.
        self::$summit->setRegistrationBeginDate(new \DateTime('-1 day'));
        self::$summit->setRegistrationEndDate(new \DateTime('+30 days'));
        self::$em->persist(self::$summit);
        self::$em->flush();

        // Build a dedicated unassigned, paid, offline ticket so this test does not
        // depend on the base fixture's order #0 (already-assigned attendee / online
        // payment method, neither of which qualifies for prepaid pickup).
        $owner = self::$defaultMember;

        $order = new SummitOrder();
        $order->setSummit(self::$summit);
        $order->setOwner($owner);
        $order->setPaymentMethodOffline();
        $order->generateNumber();

        $ticket = new SummitAttendeeTicket();
        $ticket->setTicketType(self::$default_ticket_type);
        $order->addTicket($ticket);
        $ticket->activate();
        $ticket->generateNumber();
        $ticket->generateQRCode();

        self::$summit->addOrder($order);
        self::$em->persist($order);
        self::$em->flush();

        $order->setPaid();

        self::$default_prepaid_discount_code->clearTickets();
        self::$default_prepaid_discount_code->addTicket($ticket);
        self::$em->persist(self::$default_prepaid_discount_code);
        self::$em->persist($order);
        self::$em->flush();

        $service = App::make(ISummitOrderService::class);

        $payload = [
            "owner_email"      => $owner->getEmail(),
            "owner_first_name" => $owner->getFirstName(),
            "owner_last_name"  => $owner->getLastName(),
            "owner_company"    => $owner->getCompany(),
            "tickets" => [
                [
                    "type_id"             => self::$default_ticket_type->getId(),
                    "promo_code"          => self::$default_prepaid_discount_code->getCode(),
                    // Attendee is a different person than the order owner -
                    // this is the scenario AutoAssignPrePaidTicketTask exists for.
                    "attendee_company"    => "Attendee Co",
                    "attendee_first_name" => "Jane",
                    "attendee_last_name"  => "Doe",
                ],
            ]
        ];

        $result_order = $service->reserve($owner, self::$summit, $payload);
        $attendee     = $result_order->getTickets()->first()->getOwner();

        $this->assertEquals("Attendee Co", $attendee->getCompanyName());
        $this->assertEquals("Jane", $attendee->getFirstName());
        $this->assertEquals("Doe", $attendee->getSurname());
    }

    /**
     * @param string $csv_content
     * @return ISummitOrderService
     */
    private function buildTicketDataImportService(
        string $csv_content,
        ?IFileDownloadStrategy $download_strategy = null
    ): ISummitOrderService
    {
        $upload_strategy = Mockery::mock(IFileUploadStrategy::class);

        if (is_null($download_strategy)) {
            $download_strategy = Mockery::mock(IFileDownloadStrategy::class);
            $download_strategy->shouldReceive('exists')->andReturn(true);
            $download_strategy->shouldReceive('get')->andReturn($csv_content);
            $download_strategy->shouldReceive('getDriver')->andReturn('mock');
            $download_strategy->shouldReceive('delete');
        }

        return new SummitOrderService(
            App::make(ISummitTicketTypeRepository::class),
            App::make(IMemberRepository::class),
            App::make(ISummitRegistrationPromoCodeRepository::class),
            App::make(\models\summit\ISummitPromoCodeMemberReservationRepository::class),
            App::make(ISummitAttendeeRepository::class),
            App::make(ISummitOrderRepository::class),
            App::make(ISummitAttendeeTicketRepository::class),
            App::make(ISummitAttendeeBadgeRepository::class),
            App::make(ISummitRepository::class),
            App::make(ISummitAttendeeBadgePrintRuleRepository::class),
            App::make(IMemberService::class),
            App::make(IBuildDefaultPaymentGatewayProfileStrategy::class),
            $upload_strategy,
            $download_strategy,
            App::make(ICompanyRepository::class),
            App::make(ITagRepository::class),
            App::make(ISummitRefundRequestRepository::class),
            App::make(ICompanyService::class),
            App::make(ITicketFinderStrategyFactory::class),
            App::make(ITransactionService::class),
            App::make(ILockManagerService::class),
            App::make(ISummitAttendeeCheckInLogService::class)
        );
    }

    /**
     * The seed sets the registration period relative to the summit's (future) begin
     * date, so reserve() rejects with "registration period is closed" by default.
     * Open it around NOW for tests exercising the reservation flow.
     */
    private function openRegistrationPeriod(): void
    {
        $now = new \DateTime('now', new \DateTimeZone('UTC'));
        self::$summit->setRawRegistrationBeginDate((clone $now)->sub(new \DateInterval('P1D')));
        self::$summit->setRawRegistrationEndDate((clone $now)->add(new \DateInterval('P30D')));
        self::$em->persist(self::$summit);
        self::$em->flush();
    }

    private function disableDefaultBadgeType(): int
    {
        $badge_type_id = self::$default_badge_type->getId();
        self::$default_badge_type->setIsDefault(false);
        return $badge_type_id;
    }

    private function restoreDefaultBadgeType(int $badge_type_id): void
    {
        // The failed transaction's rollback already cleared self::$em, detaching the
        // original self::$default_badge_type instance - restore via a fresh lookup so
        // the flush actually persists the flag, instead of silently no-op'ing on a
        // detached entity.
        self::$default_badge_type = self::$em->find(SummitBadgeType::class, $badge_type_id);
        self::$default_badge_type->setIsDefault(true);
        self::$em->flush();
    }

    /**
     * @param string $name
     * @param string $type
     * @param array $values
     * @return SummitOrderExtraQuestionType
     */
    private function insertOrderExtraQuestion
    (
        string $name,
        string $type = ExtraQuestionTypeConstants::TextQuestionType,
        array $values = [],
        string $usage = SummitOrderExtraQuestionTypeConstants::TicketQuestionUsage,
        ?string $label = null
    ): SummitOrderExtraQuestionType
    {
        $question = new SummitOrderExtraQuestionType();
        $question->setName($name);
        $question->setLabel($label ?? $name);
        $question->setType($type);
        $question->setUsage($usage);

        foreach ($values as $value_name) {
            $value = new ExtraQuestionTypeValue();
            $value->setValue($value_name);
            $value->setLabel($value_name);
            $question->addValue($value);
        }

        self::$summit->addOrderExtraQuestion($question);
        self::$em->persist(self::$summit);
        self::$em->flush();

        return $question;
    }

    /**
     * @param SummitAttendee $attendee
     * @param SummitOrderExtraQuestionType $question
     * @param string $value
     */
    private function insertExtraQuestionAnswer(SummitAttendee $attendee, SummitOrderExtraQuestionType $question, string $value): void
    {
        $answer = new SummitOrderExtraQuestionAnswer();
        $answer->setQuestion($question);
        $answer->setValue($value);
        $attendee->addExtraQuestionAnswer($answer);
        self::$em->persist($attendee);
        self::$em->flush();
    }

    /**
     * @return SummitAttendeeTicket
     */
    private function getUnassignedTicket(): SummitAttendeeTicket
    {
        foreach (self::$summit->getOrders() as $order) {
            foreach ($order->getTickets() as $ticket) {
                if (!$ticket->hasOwner()) return $ticket;
            }
        }
        $this->fail('no unassigned ticket available on test fixture');
    }

    /**
     * @return SummitAttendee
     */
    private function getDefaultAttendee(): SummitAttendee
    {
        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, self::$defaultMember->getEmail());
        $this->assertNotNull($attendee);
        return $attendee;
    }

    /**
     * The reserve endpoint is also exposed on the public API (routes/public_api.php)
     * with no authenticated member: reserve() accepts ?Member and every saga task
     * takes ?Member $owner (ReserveOrderTask carries the whole guest branch), so a
     * null owner must produce a valid guest reservation keyed by owner_email.
     */
    public function testReserveAsGuestWithoutMemberCreatesOrder()
    {
        $this->openRegistrationPeriod();
        $service = App::make(ISummitOrderService::class);

        $guest_email = sprintf('guest-%s@test.com', uniqid());
        $payload = [
            "owner_email" => $guest_email,
            "owner_first_name" => "Guest",
            "owner_last_name" => "Buyer",
            "owner_company" => "Pumant",
            "tickets" => [
                ["type_id" => self::$default_ticket_type->getId()],
            ],
        ];

        $order = $service->reserve(null, self::$summit, $payload);

        $this->assertNotNull($order);
        $this->assertEquals($guest_email, $order->getOwnerEmail());
        $this->assertFalse($order->hasOwner());
    }

    /**
     * Guest buyer with more than one ticket: the auto-assign-first-ticket rule
     * (buyer without paid orders + multi-ticket order) must also work with a null
     * owner, sourcing the attendee data from the payload's owner_* fields.
     */
    public function testReserveAsGuestWithMultipleTicketsAutoAssignsFirstTicket()
    {
        $this->openRegistrationPeriod();
        $service = App::make(ISummitOrderService::class);

        $guest_email = sprintf('guest-multi-%s@test.com', uniqid());
        $payload = [
            "owner_email" => $guest_email,
            "owner_first_name" => "Guest",
            "owner_last_name" => "Buyer",
            "owner_company" => "Pumant",
            "tickets" => [
                ["type_id" => self::$default_ticket_type->getId()],
                ["type_id" => self::$default_ticket_type->getId()],
            ],
        ];

        $order = $service->reserve(null, self::$summit, $payload);

        $this->assertNotNull($order);
        $this->assertCount(2, $order->getTickets());
        // exactly the first ticket gets auto-assigned to the guest buyer
        $assigned = [];
        foreach ($order->getTickets() as $ticket) {
            if ($ticket->hasOwner()) $assigned[] = $ticket->getOwnerEmail();
        }
        $this->assertEquals([$guest_email], $assigned);
    }

    private function buildReserveOrderTaskThrowing(string $index_name, string $owner_email): ReserveOrderTask
    {
        $tx_service = Mockery::mock(ITransactionService::class);
        // the violation is raised by the root flush after the closure returns, so the
        // transaction call itself is what throws
        $tx_service->shouldReceive('transaction')->andThrow(
            new UniqueConstraintViolationException(
                new PDODriverException(
                    sprintf("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '1-%s' for key '%s'", $owner_email, $index_name),
                    '23000',
                    1062
                ),
                null
            )
        );

        return new ReserveOrderTask(
            null,
            self::$summit,
            ["owner_email" => $owner_email],
            Mockery::mock(IBuildDefaultPaymentGatewayProfileStrategy::class),
            Mockery::mock(IMemberRepository::class),
            Mockery::mock(ISummitAttendeeRepository::class),
            Mockery::mock(ISummitAttendeeTicketRepository::class),
            Mockery::mock(ICompanyRepository::class),
            Mockery::mock(ICompanyService::class),
            $tx_service
        );
    }

    /**
     * A concurrent reserve for the same attendee email loses the race on the
     * (SummitID, Email) unique index: it must be rejected as a 412 ValidationException.
     */
    public function testReserveOrderTaskTranslatesDuplicateAttendeeToValidationException()
    {
        $email = sprintf('dup-%s@test.com', uniqid());
        $task = $this->buildReserveOrderTaskThrowing('SummitAttendee_Email_SummitID', $email);

        try {
            $task->run([]);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            // the message must not name anyone: the colliding attendee may not be the buyer
            $this->assertStringNotContainsString($email, $ex->getMessage());
            $this->assertStringContainsString('one of the attendees on this order', $ex->getMessage());
            $this->assertInstanceOf(UniqueConstraintViolationException::class, $ex->getPrevious());
        }
    }

    /**
     * A unique violation on any other index must keep propagating unchanged.
     */
    public function testReserveOrderTaskRethrowsOtherUniqueConstraintViolations()
    {
        $task = $this->buildReserveOrderTaskThrowing('SomeOther_Unique_Index', 'other@test.com');

        $this->expectException(UniqueConstraintViolationException::class);
        $task->run([]);
    }

    /**
     * Drives a real root flush into the (SummitID, Email) unique index: another process creates
     * the attendee between ReserveOrderTask's lookup and the flush (the payment provider call
     * window). The saga must answer 412 and give back the stock and the member quota.
     */
    public function testReserveLosingTheAttendeeRaceReleasesStockAndQuotaAndCanBeRetried()
    {
        Queue::fake();
        $this->openRegistrationPeriod();

        $ticket_type = $this->createCappedTicketType(10);

        // member quotas are only reserved for domain authorized codes with a per account limit
        $promo_code = new DomainAuthorizedSummitRegistrationDiscountCode();
        $promo_code->setCode('TEST_DA_' . uniqid());
        $promo_code->setAmount(15);
        $promo_code->setQuantityAvailable(10);
        $promo_code->setQuantityPerAccount(2);
        $promo_code->setAllowedEmailDomains(['@' . substr(strrchr(self::$defaultMember->getEmail(), '@'), 1)]);
        $promo_code->addAllowedTicketType($ticket_type);
        self::$summit->addPromoCode($promo_code);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $summit_id = self::$summit->getId();
        $member_id = self::$defaultMember->getId();
        $ticket_type_id = $ticket_type->getId();
        $promo_code_id = $promo_code->getId();
        $attendee_email = sprintf('friend-%s@test.com', uniqid());

        $quantity_sold = fn() => intval(DB::table('SummitTicketType')->where('ID', $ticket_type_id)->value('QuantitySold'));
        $quota_used = fn() => intval(DB::table('SummitPromoCodeMemberReservation')
            ->where('PromoCodeID', $promo_code_id)->where('MemberID', $member_id)->value('QtyUsed'));
        $order_count = fn() => DB::table('SummitOrder')->where('SummitID', $summit_id)->count();

        $initial_quantity_sold = $quantity_sold();
        $initial_order_count = $order_count();
        $during_race = null;

        $gateway = $this->mockGateway();
        $gateway->shouldReceive('preProcessOrder')->andReturnUsing(
            function (SummitOrder $order) use (&$during_race, $quantity_sold, $quota_used, $summit_id, $attendee_email) {
                if (is_null($during_race)) {
                    $during_race = [$quantity_sold(), $quota_used()];
                    // DB facade uses its own connection, outside of the Doctrine transaction
                    DB::table('SummitAttendee')->insert([
                        'ClassName' => 'SummitAttendee',
                        'Created'   => now(),
                        'LastEdited' => now(),
                        'SummitID'  => $summit_id,
                        'Email'     => $attendee_email,
                    ]);
                }
                return $order;
            }
        );
        $service = $this->buildOrderServiceWithGateway($gateway);

        $payload = [
            "owner_email" => self::$defaultMember->getEmail(),
            "owner_first_name" => "Race",
            "owner_last_name" => "Loser",
            "tickets" => [
                ["type_id" => $ticket_type_id, "promo_code" => $promo_code->getCode(), "attendee_email" => $attendee_email],
            ],
        ];

        try {
            $service->reserve(self::$defaultMember, self::$summit, $payload);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('one of the attendees on this order', $ex->getMessage());
            $this->assertInstanceOf(UniqueConstraintViolationException::class, $ex->getPrevious());
        }

        // stock and quota were taken when the race was lost, and are released afterwards
        $this->assertSame([$initial_quantity_sold + 1, 1], $during_race);
        $this->assertSame($initial_quantity_sold, $quantity_sold());
        $this->assertSame(0, $quota_used());
        $this->assertSame($initial_order_count, $order_count());

        // the failed flush cleared the EntityManager, reload as a new request would
        self::$em = Registry::getManager(SilverstripeBaseModel::EntityManager);
        self::$em->clear();
        self::$summit = self::$em->find(Summit::class, $summit_id);
        self::$defaultMember = self::$em->find(Member::class, $member_id);

        $order = $service->reserve(self::$defaultMember, self::$summit, $payload);

        $this->assertNotNull($order);
        $this->assertSame($initial_order_count + 1, $order_count());
        $this->assertSame($initial_quantity_sold + 1, $quantity_sold());
        $this->assertSame(1, $quota_used());

        // release the seat so the fixture teardown can delete the ticket type
        $service->cancel(self::$summit, $order->getHash());
    }

    /**
     * ReserveTicketsTask rejects a reservation on a sold-out ticket type, and the
     * saga compensation leaves no order behind.
     */
    public function testReserveFailsWhenTicketTypeSoldOut()
    {
        $this->openRegistrationPeriod();
        $service = App::make(ISummitOrderService::class);

        $sold_out_type = new SummitTicketType();
        $sold_out_type->setName('RESERVE SOLD OUT TICKET TYPE');
        $sold_out_type->setCost(100);
        $sold_out_type->setCurrency('USD');
        $sold_out_type->setQuantity2Sell(1);
        $sold_out_type->setAudience(SummitTicketType::Audience_All);
        self::$summit->addTicketType($sold_out_type);
        self::$em->persist(self::$summit);
        self::$em->flush();
        $sold_out_type->sell(1);
        self::$em->flush();

        $initial_order_count = self::$summit->getOrders()->count();

        $payload = [
            "owner_email" => sprintf('guest-soldout-%s@test.com', uniqid()),
            "owner_first_name" => "Guest",
            "owner_last_name" => "Buyer",
            "tickets" => [
                ["type_id" => $sold_out_type->getId()],
            ],
        ];

        try {
            $service->reserve(null, self::$summit, $payload);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('not available', $ex->getMessage());
        }

        self::$em->clear();
        self::$summit = self::$summit_repository->find(self::$summit->getId());
        $this->assertEquals($initial_order_count, self::$summit->getOrders()->count());
    }

    /**
     * ApplyPromoCodeTask (last saga task) rejects a speakers promo code that is not
     * assigned to the buyer. The saga compensation must then delete the order that
     * ReserveOrderTask already committed and restore the ticket type stock, and the
     * caller must see the original ValidationException, not a detached-entity error.
     */
    public function testReserveRejectedByPromoCodeLeavesNoOrderAndRestoresStock()
    {
        $this->openRegistrationPeriod();
        $service = App::make(ISummitOrderService::class);

        $promo_code = new SpeakersRegistrationDiscountCode();
        $promo_code->setCode('TEST_SPK_DC_' . uniqid());
        $promo_code->setType(PromoCodesConstants::SpeakerSummitRegistrationPromoCodeTypes[0]);
        $promo_code->setAmount(100);
        $promo_code->addAllowedTicketType(self::$default_ticket_type);
        self::$summit->addPromoCode($promo_code);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $ticket_type_id = self::$default_ticket_type->getId();
        $initial_quantity_sold = self::$default_ticket_type->getQuantitySold();
        $initial_order_count = self::$summit->getOrders()->count();
        $buyer_email = sprintf('not-a-speaker-%s@test.com', uniqid());

        $payload = [
            "owner_email" => $buyer_email,
            "owner_first_name" => "Not",
            "owner_last_name" => "Speaker",
            "owner_company" => "Pumant",
            "tickets" => [
                ["type_id" => $ticket_type_id, "promo_code" => $promo_code->getCode()],
            ],
        ];

        try {
            $service->reserve(null, self::$summit, $payload);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('is not valid for', $ex->getMessage());
        }

        self::$em->clear();
        self::$summit = self::$summit_repository->find(self::$summit->getId());
        $this->assertEquals($initial_order_count, self::$summit->getOrders()->count());

        $reFetchedTicketType = self::$em->find(SummitTicketType::class, $ticket_type_id);
        $this->assertEquals($initial_quantity_sold, $reFetchedTicketType->getQuantitySold());
    }

    /**
     * Each promo code is applied on its own transaction. When a later code of the same
     * order is rejected, the usage already applied for the first one must be released
     * together with the deleted order.
     */
    public function testReserveRejectedOnSecondPromoCodeReleasesFirstCodeUsage()
    {
        $this->openRegistrationPeriod();
        $service = $this->buildOrderServiceWithPassThroughGateway();

        $regular_code = new SummitRegistrationDiscountCode();
        $regular_code->setCode('TEST_DC_' . uniqid());
        $regular_code->setAmount(15);
        $regular_code->setQuantityAvailable(10);
        $regular_code->addAllowedTicketType(self::$default_ticket_type);
        self::$summit->addPromoCode($regular_code);

        // the buyer is not assigned to this speakers code: ApplyPromoCodeTask rejects it
        $speakers_code = new SpeakersRegistrationDiscountCode();
        $speakers_code->setCode('TEST_SPK_DC_' . uniqid());
        $speakers_code->setType(PromoCodesConstants::SpeakerSummitRegistrationPromoCodeTypes[0]);
        $speakers_code->setAmount(100);
        $speakers_code->addAllowedTicketType(self::$default_ticket_type);
        self::$summit->addPromoCode($speakers_code);

        self::$em->persist(self::$summit);
        self::$em->flush();

        $regular_code_id = $regular_code->getId();
        $ticket_type_id = self::$default_ticket_type->getId();
        $initial_quantity_used = $regular_code->getQuantityUsed();

        $payload = [
            "owner_email" => sprintf('not-a-speaker-%s@test.com', uniqid()),
            "owner_first_name" => "Not",
            "owner_last_name" => "Speaker",
            "owner_company" => "Pumant",
            "tickets" => [
                ["type_id" => $ticket_type_id, "promo_code" => $regular_code->getCode()],
                ["type_id" => $ticket_type_id, "promo_code" => $speakers_code->getCode()],
            ],
        ];

        try {
            $service->reserve(null, self::$summit, $payload);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('is not valid for', $ex->getMessage());
        }

        self::$em->clear();
        $re_fetched_code = self::$em->find(SummitRegistrationPromoCode::class, $regular_code_id);
        $this->assertEquals($initial_quantity_used, $re_fetched_code->getQuantityUsed());
    }

    /**
     * A speaker whose reservation was rejected because of another ticket's promo code
     * must keep their speakers code unredeemed, so they can reserve again right away.
     */
    public function testReserveRejectedOnSecondPromoCodeLeavesSpeakersCodeRedeemable()
    {
        $this->openRegistrationPeriod();
        $service = $this->buildOrderServiceWithPassThroughGateway();

        $buyer_email = self::$defaultSpeaker->getEmail();

        $speakers_code = new SpeakersRegistrationDiscountCode();
        $speakers_code->setCode('TEST_SPK_DC_' . uniqid());
        $speakers_code->setType(PromoCodesConstants::SpeakerSummitRegistrationPromoCodeTypes[0]);
        $speakers_code->setAmount(100);
        $speakers_code->addAllowedTicketType(self::$default_ticket_type);
        $speakers_code->assignSpeaker(self::$defaultSpeaker);
        self::$summit->addPromoCode($speakers_code);

        // expired: PreProcessReservationTask does not check the validity period, so it is
        // ApplyPromoCodeTask that rejects it, after the speakers code was already applied
        $now = new \DateTime('now', new \DateTimeZone('UTC'));
        $expired_code = new SummitRegistrationDiscountCode();
        $expired_code->setCode('TEST_DC_' . uniqid());
        $expired_code->setAmount(15);
        $expired_code->setQuantityAvailable(10);
        $expired_code->setValidSinceDate((clone $now)->sub(new \DateInterval('P10D')));
        $expired_code->setValidUntilDate((clone $now)->sub(new \DateInterval('P5D')));
        $expired_code->addAllowedTicketType(self::$default_ticket_type);
        self::$summit->addPromoCode($expired_code);

        self::$em->persist(self::$summit);
        self::$em->flush();

        $speakers_code_id = $speakers_code->getId();
        $speaker_id = self::$defaultSpeaker->getId();
        $ticket_type_id = self::$default_ticket_type->getId();

        $payload = [
            "owner_email" => $buyer_email,
            "owner_first_name" => "Sebastian",
            "owner_last_name" => "Marcet",
            "owner_company" => "Pumant",
            "tickets" => [
                ["type_id" => $ticket_type_id, "promo_code" => $speakers_code->getCode()],
                ["type_id" => $ticket_type_id, "promo_code" => $expired_code->getCode()],
            ],
        ];

        try {
            $service->reserve(null, self::$summit, $payload);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('is not a valid code', $ex->getMessage());
        }

        self::$em->clear();
        $re_fetched_code = self::$em->find(SummitRegistrationPromoCode::class, $speakers_code_id);
        $speaker = self::$em->find(PresentationSpeaker::class, $speaker_id);
        $assignment = $re_fetched_code->getSpeakerAssignment($speaker);
        $this->assertNotNull($assignment);
        $this->assertNull($assignment->getRedeemedAt());

        // the speaker can retry right away with their own code
        self::$summit = self::$summit_repository->find(self::$summit->getId());
        $retry_payload = $payload;
        $retry_payload["tickets"] = [
            ["type_id" => $ticket_type_id, "promo_code" => $speakers_code->getCode()],
        ];
        $order = $service->reserve(null, self::$summit, $retry_payload);
        $this->assertNotNull($order);

        // release the seat so the fixture teardown can delete the ticket type
        $service->cancel(self::$summit, $order->getHash());
    }

    /**
     * ReserveTicketsTask rejects orders mixing ticket types of different currencies.
     */
    public function testReserveFailsWhenTicketCurrenciesAreMixed()
    {
        $this->openRegistrationPeriod();
        $service = App::make(ISummitOrderService::class);

        $eur_type = new SummitTicketType();
        $eur_type->setName('RESERVE EUR TICKET TYPE');
        $eur_type->setCost(100);
        $eur_type->setCurrency('EUR');
        $eur_type->setQuantity2Sell(10);
        $eur_type->setAudience(SummitTicketType::Audience_All);
        self::$summit->addTicketType($eur_type);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $payload = [
            "owner_email" => sprintf('guest-currency-%s@test.com', uniqid()),
            "owner_first_name" => "Guest",
            "owner_last_name" => "Buyer",
            "tickets" => [
                ["type_id" => self::$default_ticket_type->getId()],
                ["type_id" => $eur_type->getId()],
            ],
        ];

        try {
            $service->reserve(null, self::$summit, $payload);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('same currency', $ex->getMessage());
        }
    }

    /**
     * PreOrderValidationTask rejects any reservation outside the summit's
     * registration period.
     */
    public function testReserveFailsWhenRegistrationPeriodClosed()
    {
        // explicitly close the period (both dates in the past)
        $now = new \DateTime('now', new \DateTimeZone('UTC'));
        self::$summit->setRawRegistrationBeginDate((clone $now)->sub(new \DateInterval('P30D')));
        self::$summit->setRawRegistrationEndDate((clone $now)->sub(new \DateInterval('P1D')));
        self::$em->persist(self::$summit);
        self::$em->flush();

        $service = App::make(ISummitOrderService::class);

        $payload = [
            "owner_email" => sprintf('guest-closed-%s@test.com', uniqid()),
            "owner_first_name" => "Guest",
            "owner_last_name" => "Buyer",
            "tickets" => [
                ["type_id" => self::$default_ticket_type->getId()],
            ],
        ];

        try {
            $service->reserve(null, self::$summit, $payload);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('registration period is closed', $ex->getMessage());
        }
    }

    /**
     * checkout() on a free order needs no payment gateway: it must mark the order
     * paid right away.
     */
    public function testCheckoutSetsFreeOrderAsPaid()
    {
        $this->openRegistrationPeriod();
        $service = App::make(ISummitOrderService::class);

        $free_type = new SummitTicketType();
        $free_type->setName('FREE TICKET TYPE');
        $free_type->setCost(0);
        $free_type->setCurrency('USD');
        $free_type->setQuantity2Sell(10);
        $free_type->setAudience(SummitTicketType::Audience_All);
        self::$summit->addTicketType($free_type);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $payload = [
            "owner_email" => sprintf('guest-free-%s@test.com', uniqid()),
            "owner_first_name" => "Guest",
            "owner_last_name" => "Buyer",
            "tickets" => [
                ["type_id" => $free_type->getId()],
            ],
        ];

        $order = $service->reserve(null, self::$summit, $payload);
        $this->assertTrue($order->isFree());

        $order = $service->checkout(self::$summit, $order->getHash(), []);

        $this->assertTrue($order->isPaid());
    }

    public function testCheckoutFailsWhenOrderNotFound()
    {
        $service = App::make(ISummitOrderService::class);

        try {
            $service->checkout(self::$summit, 'non-existent-hash-' . uniqid(), []);
            $this->fail('Expected EntityNotFoundException was not thrown');
        } catch (EntityNotFoundException $ex) {
            $this->assertStringContainsString('Order not found', $ex->getMessage());
        }
    }

    /**
     * A cancelled reservation can not be checked out - the buyer must start over.
     */
    public function testCheckoutFailsWhenOrderIsCancelled()
    {
        $this->openRegistrationPeriod();
        $service = App::make(ISummitOrderService::class);

        $payload = [
            "owner_email" => sprintf('guest-cancelled-%s@test.com', uniqid()),
            "owner_first_name" => "Guest",
            "owner_last_name" => "Buyer",
            "tickets" => [
                ["type_id" => self::$default_ticket_type->getId()],
            ],
        ];

        $order = $service->reserve(null, self::$summit, $payload);
        $hash = $order->getHash();

        $service->cancel(self::$summit, $hash);

        try {
            $service->checkout(self::$summit, $hash, []);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('canceled', $ex->getMessage());
        }
    }

    /**
     * End-to-end cancel: abandoning a reservation must return the consumed seat to
     * the ticket type inventory and mark the order cancelled - a bug here means
     * overselling or phantom capacity.
     */
    public function testCancelRestoresTicketAvailabilityAndCancelsOrder()
    {
        $this->openRegistrationPeriod();
        $service = App::make(ISummitOrderService::class);

        $capacity_type = new SummitTicketType();
        $capacity_type->setName('CANCEL CAPACITY TICKET TYPE');
        $capacity_type->setCost(100);
        $capacity_type->setCurrency('USD');
        $capacity_type->setQuantity2Sell(20);
        $capacity_type->setAudience(SummitTicketType::Audience_All);
        self::$summit->addTicketType($capacity_type);
        self::$em->persist(self::$summit);
        self::$em->flush();
        $type_id = $capacity_type->getId();

        $payload = [
            "owner_email" => sprintf('guest-cancel-%s@test.com', uniqid()),
            "owner_first_name" => "Guest",
            "owner_last_name" => "Buyer",
            "tickets" => [
                ["type_id" => $type_id],
            ],
        ];

        $order = $service->reserve(null, self::$summit, $payload);
        $hash = $order->getHash();

        self::$em->clear();
        $capacity_type = self::$em->find(SummitTicketType::class, $type_id);
        $this->assertEquals(1, $capacity_type->getQuantitySold(), 'The reservation must consume one seat');

        self::$summit = self::$summit_repository->find(self::$summit->getId());
        $cancelled_order = $service->cancel(self::$summit, $hash);
        $this->assertTrue($cancelled_order->isCancelled());

        self::$em->clear();
        $capacity_type = self::$em->find(SummitTicketType::class, $type_id);
        $this->assertEquals(0, $capacity_type->getQuantitySold(), 'Cancelling must return the seat to inventory');
    }

    public function testCancelFailsWhenOrderHashNotFound()
    {
        $service = App::make(ISummitOrderService::class);

        try {
            $service->cancel(self::$summit, 'non-existent-hash-' . uniqid());
            $this->fail('Expected EntityNotFoundException was not thrown');
        } catch (EntityNotFoundException $ex) {
            $this->assertStringContainsString('order not found', $ex->getMessage());
        }
    }

    public function testImportTicketDataSetsExtraQuestionAnswerOnNewAttendee()
    {
        Queue::fake();

        $question = $this->insertOrderExtraQuestion('Dietary Requirements');
        $ticket = $this->getUnassignedTicket();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,extra_question:Dietary Requirements
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,Vegan
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');

        $this->assertNotNull($attendee);
        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);
        $this->assertEquals('Vegan', $answer->getValue());
    }

    public function testImportTicketDataUpdatesExtraQuestionAnswerOnExistingAttendee()
    {
        Queue::fake();

        // background import runs without an authenticated admin, so answer updates
        // are gated by the summit level setting
        self::$summit->setAllowUpdateAttendeeExtraQuestions(true);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $question = $this->insertOrderExtraQuestion('Dietary Requirements');
        $attendee = $this->getDefaultAttendee();

        // SummitAttendee::canChangeAnswerValue caches per attendee id for 60 secs,
        // drop any stale entry from a previous run ( attendee ids are reused across DB re-seeds )
        Cache::forget(sprintf("SummitAttendee.canChangeAnswerValue.%s", $attendee->getId()));
        $this->insertExtraQuestionAnswer($attendee, $question, 'Meat');

        $ticket = $attendee->getTickets()->first();

        $csv_content = <<<CSV
number,attendee_email,extra_question:Dietary Requirements
{$ticket->getNumber()},{$attendee->getEmail()},Vegan
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);
        $this->assertEquals('Vegan', $answer->getValue());
    }

    public function testImportTicketDataSkipsUnknownExtraQuestion()
    {
        Queue::fake();

        $this->insertOrderExtraQuestion('Dietary Requirements');
        $ticket = $this->getUnassignedTicket();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,extra_question:Nonexistent Question
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,Some Value
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        // row is still processed ( attendee created and ticket assigned ), unknown question is skipped
        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');

        $this->assertNotNull($attendee);
        $this->assertCount(0, $attendee->getExtraQuestionAnswers());
    }

    public function testImportTicketDataIgnoresEmptyExtraQuestionValue()
    {
        Queue::fake();

        $question = $this->insertOrderExtraQuestion('Dietary Requirements');
        $attendee = $this->getDefaultAttendee();
        $this->insertExtraQuestionAnswer($attendee, $question, 'Vegan');

        $ticket = $attendee->getTickets()->first();

        $csv_content = <<<CSV
number,attendee_email,extra_question:Dietary Requirements
{$ticket->getNumber()},{$attendee->getEmail()},
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        // former answer is preserved, empty values never clear answers
        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);
        $this->assertEquals('Vegan', $answer->getValue());
    }

    public function testImportTicketDataListQuestionStoresValueIds()
    {
        Queue::fake();

        $question = $this->insertOrderExtraQuestion
        (
            'T-Shirt Size',
            ExtraQuestionTypeConstants::CheckBoxListQuestionType,
            ['Small', 'Large']
        );

        $ticket = $this->getUnassignedTicket();

        // reversed token order on purpose: stored value ids are normalized ( sorted )
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,extra_question:T-Shirt Size
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,Large|Small
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');

        $this->assertNotNull($attendee);
        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);

        $expected_value_ids = [
            $question->getValueByName('Small')->getId(),
            $question->getValueByName('Large')->getId(),
        ];
        sort($expected_value_ids);
        $this->assertEquals(implode(',', $expected_value_ids), $answer->getValue());
    }

    public function testImportTicketDataDuplicatedTokenOnSingleValueQuestionIsAccepted()
    {
        Queue::fake();

        $question = $this->insertOrderExtraQuestion
        (
            'Meal Preference',
            ExtraQuestionTypeConstants::RadioButtonListQuestionType,
            ['Vegan', 'Meat']
        );

        $ticket = $this->getUnassignedTicket();

        // duplicated token ( e.g. spreadsheet drag-fill artifact ): one distinct value selected,
        // must not be rejected by the single-value guard
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,extra_question:Meal Preference
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,Vegan|Vegan
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($attendee);

        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);
        $this->assertEquals(strval($question->getValueByName('Vegan')->getId()), $answer->getValue());
    }

    public function testImportTicketDataDuplicatedTokenOnCheckBoxListStoresUniqueValueIds()
    {
        Queue::fake();

        $question = $this->insertOrderExtraQuestion
        (
            'T-Shirt Size',
            ExtraQuestionTypeConstants::CheckBoxListQuestionType,
            ['Small', 'Large']
        );

        $ticket = $this->getUnassignedTicket();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,extra_question:T-Shirt Size
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,Large|Large
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($attendee);

        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);
        // stored form is unique value ids: "5,5" would render duplicated labels ( getNiceValue )
        // and resist later correction under the answer-change lock ( "5,5" != "5" reads as a change )
        $this->assertEquals(strval($question->getValueByName('Large')->getId()), $answer->getValue());
    }

    public function testImportTicketDataBadgeFeaturesStillClearedAndReSet()
    {
        Queue::fake();

        $feature1 = new SummitBadgeFeatureType();
        $feature1->setName('FEATURE 1');
        self::$summit->addFeatureType($feature1);

        $feature2 = new SummitBadgeFeatureType();
        $feature2->setName('FEATURE 2');
        self::$summit->addFeatureType($feature2);

        $question = $this->insertOrderExtraQuestion('Dietary Requirements');

        // use an unassigned ticket: SummitTicketType::applyTo auto-creates a badge per ticket with
        // a DB-consistent one-to-one. The fixture's assigned tickets share a single badge entity
        // whose ticket FK can only point at one of them, and the import re-reads the ticket with
        // HINT_REFRESH ( getByNumberExclusiveLock ), so DB state is what the service sees.
        $ticket = $this->getUnassignedTicket();
        $ticket->getBadge()->addFeature($feature1);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,badge_type_name,FEATURE 1,FEATURE 2,extra_question:Dietary Requirements
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,BADGE TYPE1,0,1,Vegan
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        // badge features are cleared and re set from the csv columns
        // ( re-read the badge from the ticket, the import may have refreshed the association )
        $feature_names = [];
        foreach ($ticket->getBadge()->getFeatures() as $feature) {
            $feature_names[] = $feature->getName();
        }
        $this->assertEquals(['FEATURE 2'], $feature_names);

        // extra question answer is set on the same row
        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($attendee);
        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);
        $this->assertEquals('Vegan', $answer->getValue());
    }

    public function testImportTicketDataBadgeFeatureRestrictedQuestionAnsweredInSameRowAsFeatureGrant()
    {
        Queue::fake();

        $feature = new SummitBadgeFeatureType();
        $feature->setName('VIP');
        self::$summit->addFeatureType($feature);

        $question = $this->insertOrderExtraQuestion('VIP Perk Choice');
        $question->addAllowedBadgeFeatureType($feature);
        self::$em->persist(self::$summit);
        self::$em->flush();

        // badge feature and the answer to a question restricted to that same feature,
        // both set on the same CSV row for a brand new attendee
        $ticket = $this->getUnassignedTicket();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,badge_type_name,VIP,extra_question:VIP Perk Choice
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,BADGE TYPE1,1,Yes
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        // the badge feature is granted in this same row
        $feature_names = [];
        foreach ($ticket->getBadge()->getFeatures() as $f) {
            $feature_names[] = $f->getName();
        }
        $this->assertEquals(['VIP'], $feature_names);

        // ... so the question restricted to that same feature is answerable too
        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($attendee);
        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);
        $this->assertEquals('Yes', $answer->getValue());
    }

    public function testImportTicketDataBadgeFeatureRestrictedQuestionSameRowForExistingAttendee()
    {
        Queue::fake();

        $feature = new SummitBadgeFeatureType();
        $feature->setName('VIP');
        self::$summit->addFeatureType($feature);

        $question = $this->insertOrderExtraQuestion('VIP Perk Choice');
        $question->addAllowedBadgeFeatureType($feature);
        self::$em->persist(self::$summit);
        self::$em->flush();

        // existing attendee: the badge-features result cache gets warmed pre-grant earlier in the
        // same row ( updateStatus during the reassign path ), so this exercises the cache eviction
        $attendee = $this->getDefaultAttendee();
        $ticket = $attendee->getTickets()->first();

        $csv_content = <<<CSV
number,attendee_email,badge_type_name,VIP,extra_question:VIP Perk Choice
{$ticket->getNumber()},{$attendee->getEmail()},BADGE TYPE1,1,Yes
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);
        $this->assertEquals('Yes', $answer->getValue());
    }

    public function testImportTicketDataSkipsOrderScopedExtraQuestion()
    {
        Queue::fake();

        $question = $this->insertOrderExtraQuestion
        (
            'Billing Notes',
            ExtraQuestionTypeConstants::TextQuestionType,
            [],
            SummitOrderExtraQuestionTypeConstants::OrderQuestionUsage
        );

        $ticket = $this->getUnassignedTicket();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,extra_question:Billing Notes
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,Some Value
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        // row still processes ( attendee created, ticket assigned ), order-scoped question is skipped
        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($attendee);
        $this->assertNull($attendee->getExtraQuestionAnswerByQuestion($question));
        $this->assertCount(0, $attendee->getExtraQuestionAnswers());
    }

    public function testImportTicketDataPreservesLockedAnswerWhenUpdatesDisallowed()
    {
        Queue::fake();

        // no authenticated admin during a queued import, so with the summit setting off
        // an existing non-empty answer can not be changed
        self::$summit->setAllowUpdateAttendeeExtraQuestions(false);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $question = $this->insertOrderExtraQuestion('Dietary Requirements');
        $attendee = $this->getDefaultAttendee();
        $this->insertExtraQuestionAnswer($attendee, $question, 'Meat');

        Cache::forget(sprintf("SummitAttendee.canChangeAnswerValue.%s", $attendee->getId()));

        $ticket = $attendee->getTickets()->first();

        $csv_content = <<<CSV
number,attendee_email,extra_question:Dietary Requirements
{$ticket->getNumber()},{$attendee->getEmail()},Vegan
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        // the locked answer is preserved, the change is skipped
        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);
        $this->assertEquals('Meat', $answer->getValue());
    }

    public function testImportTicketDataAcceptsPrefixedBadgeFeatureColumns()
    {
        Queue::fake();

        $feature1 = new SummitBadgeFeatureType();
        $feature1->setName('FEATURE 1');
        self::$summit->addFeatureType($feature1);

        $feature2 = new SummitBadgeFeatureType();
        $feature2->setName('FEATURE 2');
        self::$summit->addFeatureType($feature2);

        $ticket = $this->getUnassignedTicket();
        $ticket->getBadge()->addFeature($feature1);
        self::$em->persist(self::$summit);
        self::$em->flush();

        // canonical namespaced feature columns ( the bare-name form stays covered by
        // testImportTicketDataBadgeFeaturesStillClearedAndReSet )
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,badge_type_name,badge_feature:FEATURE 1,badge_feature:FEATURE 2
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,BADGE TYPE1,0,1
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $feature_names = [];
        foreach ($ticket->getBadge()->getFeatures() as $feature) {
            $feature_names[] = $feature->getName();
        }
        $this->assertEquals(['FEATURE 2'], $feature_names);
    }

    public function testImportTicketDataMatchesExtraQuestionByLabel()
    {
        Queue::fake();

        // the ticket csv export emits question labels as column names, so import
        // matches by name and by label ( ambiguous name/label collisions are skipped —
        // see testImportTicketDataSkipsAmbiguousExtraQuestionColumn )
        $question = $this->insertOrderExtraQuestion
        (
            'DIET_REQ',
            ExtraQuestionTypeConstants::TextQuestionType,
            [],
            SummitOrderExtraQuestionTypeConstants::TicketQuestionUsage,
            'Dietary Requirements'
        );

        $ticket = $this->getUnassignedTicket();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,extra_question:Dietary Requirements
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,Vegan
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($attendee);
        $answer = $attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);
        $this->assertEquals('Vegan', $answer->getValue());
    }

    public function testImportTicketDataSkipsAmbiguousExtraQuestionColumn()
    {
        Queue::fake();

        // question A's NAME equals question B's LABEL — the column is ambiguous and must be
        // skipped, never silently filed under either question
        $question_a = $this->insertOrderExtraQuestion
        (
            'Shirt',
            ExtraQuestionTypeConstants::TextQuestionType,
            [],
            SummitOrderExtraQuestionTypeConstants::TicketQuestionUsage,
            'Question A Label'
        );
        $question_b = $this->insertOrderExtraQuestion
        (
            'B_INTERNAL_NAME',
            ExtraQuestionTypeConstants::TextQuestionType,
            [],
            SummitOrderExtraQuestionTypeConstants::TicketQuestionUsage,
            'Shirt'
        );

        $ticket = $this->getUnassignedTicket();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,extra_question:Shirt
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,Large
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        // row still processes ( attendee created ), the ambiguous column is skipped entirely
        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($attendee);
        $this->assertNull($attendee->getExtraQuestionAnswerByQuestion($question_a));
        $this->assertNull($attendee->getExtraQuestionAnswerByQuestion($question_b));
        $this->assertCount(0, $attendee->getExtraQuestionAnswers());
    }

    public function testImportTicketDataIneligibleQuestionDoesNotMakeColumnAmbiguous()
    {
        Queue::fake();

        // question A's NAME equals question B's LABEL, but B is order scoped so it was
        // never a real candidate — the column must resolve to A, not be skipped as
        // ambiguous ( ambiguity is decided among eligible questions only )
        $question_a = $this->insertOrderExtraQuestion
        (
            'Shirt',
            ExtraQuestionTypeConstants::TextQuestionType,
            [],
            SummitOrderExtraQuestionTypeConstants::TicketQuestionUsage,
            'Question A Label'
        );
        $question_b = $this->insertOrderExtraQuestion
        (
            'B_INTERNAL_NAME',
            ExtraQuestionTypeConstants::TextQuestionType,
            [],
            SummitOrderExtraQuestionTypeConstants::OrderQuestionUsage,
            'Shirt'
        );

        $ticket = $this->getUnassignedTicket();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,extra_question:Shirt
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,Large
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($attendee);
        $answer = $attendee->getExtraQuestionAnswerByQuestion($question_a);
        $this->assertNotNull($answer);
        $this->assertEquals('Large', $answer->getValue());
        $this->assertNull($attendee->getExtraQuestionAnswerByQuestion($question_b));
    }

    public function testTicketCSVExportHtmlEntityLabelRoundTripsThroughImport()
    {
        Queue::fake();

        // label as stored e.g. by the Eventbrite ingestion path
        // ( SummitOrderExtraQuestionTypeService::seedSummitOrderExtraQuestionTypesFromEventBrite )
        // or by an admin entering basic markup through the normal API ( HTMLPurifier permits
        // <b>/<i>/<a>/... by default ) — the raw stored label contains an HTML entity, but the
        // export header is the sanitized ( html_entity_decode(strip_tags(...)) ) form
        $question = $this->insertOrderExtraQuestion
        (
            'DIET_REQ',
            ExtraQuestionTypeConstants::TextQuestionType,
            [],
            SummitOrderExtraQuestionTypeConstants::TicketQuestionUsage,
            'Caf&eacute; Preference'
        );

        $attendee = $this->getDefaultAttendee();
        $ticket = $attendee->getTickets()->first();

        // export: header is the sanitized label, not the raw stored one
        $values = SerializerRegistry::getInstance()
            ->getSerializer($ticket, SerializerRegistry::SerializerType_CSV)
            ->serialize(null, [], [], [
                'ticket_questions' => [$question],
                'answers_by_owner' => [$attendee->getId() => [$question->getId() => 'Vegan']],
            ]);

        $question_column = 'extra_question:Café Preference';
        $this->assertArrayHasKey($question_column, $values);
        $this->assertEquals('Vegan', $values[$question_column]);

        // re-import the exact exported header + cell, verbatim, for a new attendee — must resolve
        // against the sanitized label, since getOrderExtraQuestionByLabel()'s raw-label match can
        // never equal the sanitized exported header
        $unassigned = $this->getUnassignedTicket();
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,{$question_column}
{$unassigned->getNumber()},new.attendee@nowhere.com,New,Attendee,Vegan
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $new_attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($new_attendee);
        $answer = $new_attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer, 'expected the CSV export/import round trip to preserve the answer');
        $this->assertEquals('Vegan', $answer->getValue());
    }

    public function testTicketCSVExportMultiValueAnswerRoundTripsThroughImport()
    {
        Queue::fake();

        $question = $this->insertOrderExtraQuestion
        (
            'T-Shirt Size',
            ExtraQuestionTypeConstants::CheckBoxListQuestionType,
            ['Small', 'Large']
        );

        $small_id = $question->getValueByName('Small')->getId();
        $large_id = $question->getValueByName('Large')->getId();
        $stored_value = sprintf('%s,%s', $small_id, $large_id);

        $attendee = $this->getDefaultAttendee();
        $ticket = $attendee->getTickets()->first();

        // export: headers use the import's column prefix, multi-value cells the import's "|" separator
        $values = SerializerRegistry::getInstance()
            ->getSerializer($ticket, SerializerRegistry::SerializerType_CSV)
            ->serialize(null, [], [], [
                'ticket_questions' => [$question],
                'answers_by_owner' => [$attendee->getId() => [$question->getId() => $stored_value]],
            ]);

        $question_column = 'extra_question:T-Shirt Size';
        $this->assertArrayHasKey($question_column, $values);
        $this->assertEquals('Small|Large', $values[$question_column]);

        // ... and the exported cell re-imports as-is for a new attendee
        $unassigned = $this->getUnassignedTicket();
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,{$question_column}
{$unassigned->getNumber()},new.attendee@nowhere.com,New,Attendee,{$values[$question_column]}
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $new_attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($new_attendee);
        $answer = $new_attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);

        $expected_value_ids = [$small_id, $large_id];
        sort($expected_value_ids);
        $this->assertEquals(implode(',', $expected_value_ids), $answer->getValue());
    }

    public function testTicketCSVExportKeepsChoiceLabelledZeroThroughImport()
    {
        Queue::fake();

        // "0" is a real choice label ( e.g. number of guests ), not an empty one
        $question = $this->insertOrderExtraQuestion
        (
            'Extra Guests',
            ExtraQuestionTypeConstants::CheckBoxListQuestionType,
            ['0', '1']
        );

        $zero_id = $question->getValueByName('0')->getId();
        $one_id = $question->getValueByName('1')->getId();

        $attendee = $this->getDefaultAttendee();
        $ticket = $attendee->getTickets()->first();

        $values = SerializerRegistry::getInstance()
            ->getSerializer($ticket, SerializerRegistry::SerializerType_CSV)
            ->serialize(null, [], [], [
                'ticket_questions' => [$question],
                'answers_by_owner' => [$attendee->getId() => [$question->getId() => sprintf('%s,%s', $zero_id, $one_id)]],
            ]);

        $question_column = 'extra_question:Extra Guests';
        $this->assertEquals('0|1', $values[$question_column]);

        $unassigned = $this->getUnassignedTicket();
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,{$question_column}
{$unassigned->getNumber()},new.attendee@nowhere.com,New,Attendee,{$values[$question_column]}
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $new_attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($new_attendee);
        $answer = $new_attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer);

        $expected_value_ids = [$zero_id, $one_id];
        sort($expected_value_ids);
        $this->assertEquals(implode(',', $expected_value_ids), $answer->getValue());
    }

    public function testImportTicketDataAcceptsNonAsciiBadgeFeatureColumn()
    {
        Queue::fake();

        // CSVReader transliterates header names to ascii, so the row key for this column is
        // "badge_feature:Cafe Access", not the feature's real name
        $feature = new SummitBadgeFeatureType();
        $feature->setName('Café Access');
        self::$summit->addFeatureType($feature);

        $ticket = $this->getUnassignedTicket();
        self::$em->persist(self::$summit);
        self::$em->flush();

        // the header exactly as the ticket csv export emits it
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,badge_type_name,badge_feature:Café Access
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,BADGE TYPE1,1
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $feature_names = [];
        foreach ($ticket->getBadge()->getFeatures() as $badge_feature) {
            $feature_names[] = $badge_feature->getName();
        }
        $this->assertEquals(['Café Access'], $feature_names);
    }

    public function testTicketCSVExportLabelWithNbspEntitiesRoundTripsThroughImport()
    {
        Queue::fake();

        // "&nbsp;" decodes to U+00A0 in the export header; trim() keeps it, but the csv reader's
        // transliteration turns it into a plain space
        $question = $this->insertOrderExtraQuestion
        (
            'DIET_NBSP',
            ExtraQuestionTypeConstants::TextQuestionType,
            [],
            SummitOrderExtraQuestionTypeConstants::TicketQuestionUsage,
            '&nbsp;Diet&nbsp;'
        );

        $attendee = $this->getDefaultAttendee();
        $ticket = $attendee->getTickets()->first();

        $values = SerializerRegistry::getInstance()
            ->getSerializer($ticket, SerializerRegistry::SerializerType_CSV)
            ->serialize(null, [], [], [
                'ticket_questions' => [$question],
                'answers_by_owner' => [$attendee->getId() => [$question->getId() => 'Vegan']],
            ]);

        $question_column = "extra_question:\u{00A0}Diet\u{00A0}";
        $this->assertArrayHasKey($question_column, $values);

        $unassigned = $this->getUnassignedTicket();
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,{$question_column}
{$unassigned->getNumber()},new.attendee@nowhere.com,New,Attendee,Vegan
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $new_attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($new_attendee);
        $answer = $new_attendee->getExtraQuestionAnswerByQuestion($question);
        $this->assertNotNull($answer, 'expected the CSV export/import round trip to preserve the answer');
        $this->assertEquals('Vegan', $answer->getValue());
    }

    public function testImportTicketDataLeavesBadgeFeaturesWithCollidingColumnsUnchanged()
    {
        Queue::fake();

        // "东" and "西" both transliterate to "?", so their columns both arrive as
        // "badge_feature:?" and the reader keeps only the last cell: neither can be read
        $feature1 = new SummitBadgeFeatureType();
        $feature1->setName('FEATURE 1');
        self::$summit->addFeatureType($feature1);

        $east = new SummitBadgeFeatureType();
        $east->setName('东');
        self::$summit->addFeatureType($east);

        $west = new SummitBadgeFeatureType();
        $west->setName('西');
        self::$summit->addFeatureType($west);

        $ticket = $this->getUnassignedTicket();
        $ticket->getBadge()->addFeature($east);
        self::$em->persist(self::$summit);
        self::$em->flush();

        // the badge as the export writes it: east set, west not
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,badge_type_name,badge_feature:FEATURE 1,badge_feature:东,badge_feature:西
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,BADGE TYPE1,1,1,0
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $feature_names = [];
        foreach ($ticket->getBadge()->getFeatures() as $feature) {
            $feature_names[] = $feature->getName();
        }
        sort($feature_names);
        $this->assertEquals(['FEATURE 1', '东'], $feature_names);
    }

    public function testImportTicketDataLeavesBadgeFeaturesSharingOneColumnUnchanged()
    {
        Queue::fake();

        // a single "badge_feature:东" column normalizes to "badge_feature:?", which is also
        // "西"'s canonical column: the file has no duplicate header, but the cell can not be
        // attributed to either feature
        $east = new SummitBadgeFeatureType();
        $east->setName('东');
        self::$summit->addFeatureType($east);

        $west = new SummitBadgeFeatureType();
        $west->setName('西');
        self::$summit->addFeatureType($west);

        $ticket = $this->getUnassignedTicket();
        $ticket->getBadge()->addFeature($east);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,badge_type_name,badge_feature:东
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,BADGE TYPE1,1
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $feature_names = [];
        foreach ($ticket->getBadge()->getFeatures() as $feature) {
            $feature_names[] = $feature->getName();
        }
        $this->assertEquals(['东'], $feature_names);
    }

    public function testImportTicketDataReimportedExportDoesNotRewriteAnswers()
    {
        Queue::fake();

        // with answer updates allowed, nothing but this guard keeps the rewritten cells from
        // replacing the stored answers
        self::$summit->setAllowUpdateAttendeeExtraQuestions(true);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $company = $this->insertOrderExtraQuestion('Company Name');
        $notes = $this->insertOrderExtraQuestion('Notes');
        $diet = $this->insertOrderExtraQuestion
        (
            'Diet',
            ExtraQuestionTypeConstants::CheckBoxListQuestionType,
            ['Vegan', 'Nuts, Gluten free']
        );
        $diet_value_ids = [$diet->getValueByName('Vegan')->getId(), $diet->getValueByName('Nuts, Gluten free')->getId()];
        sort($diet_value_ids);
        $diet_value = implode(',', $diet_value_ids);

        $attendee = $this->getDefaultAttendee();
        Cache::forget(sprintf("SummitAttendee.canChangeAnswerValue.%s", $attendee->getId()));
        $this->insertExtraQuestionAnswer($attendee, $company, 'Acme, Inc.');
        $this->insertExtraQuestionAnswer($attendee, $notes, "line1\nline2");
        $this->insertExtraQuestionAnswer($attendee, $diet, $diet_value);

        $ticket = $attendee->getTickets()->first();
        $values = SerializerRegistry::getInstance()
            ->getSerializer($ticket, SerializerRegistry::SerializerType_CSV)
            ->serialize(null, [], [], [
                'ticket_questions' => [$company, $notes, $diet],
                'answers_by_owner' => [$attendee->getId() => [
                    $company->getId() => 'Acme, Inc.',
                    $notes->getId() => "line1\nline2",
                    $diet->getId() => $diet_value,
                ]],
            ]);

        // the columns the import reads, written by the real exporter and re-imported unmodified
        $row = array_filter
        (
            $values,
            fn($column) => in_array($column, ['number', 'attendee_email']) || str_starts_with($column, 'extra_question:'),
            ARRAY_FILTER_USE_KEY
        );
        $csv_content = CSVExporter::getInstance()->export([$row]);
        $this->assertStringContainsString('Acme- Inc.', $csv_content);

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $this->assertEquals('Acme, Inc.', $attendee->getExtraQuestionAnswerByQuestion($company)->getValue());
        $this->assertEquals("line1\nline2", $attendee->getExtraQuestionAnswerByQuestion($notes)->getValue());
        $this->assertEquals($diet_value, $attendee->getExtraQuestionAnswerByQuestion($diet)->getValue());
    }

    public function testImportTicketDataReassignedExportDoesNotCopyPreviousOwnersAnswers()
    {
        Queue::fake();

        $company = $this->insertOrderExtraQuestion('Company Name');
        $diet = $this->insertOrderExtraQuestion
        (
            'Diet',
            ExtraQuestionTypeConstants::CheckBoxListQuestionType,
            ['Vegan', 'Nuts, Gluten free']
        );
        $diet_value_ids = [$diet->getValueByName('Vegan')->getId(), $diet->getValueByName('Nuts, Gluten free')->getId()];
        sort($diet_value_ids);
        $diet_value = implode(',', $diet_value_ids);

        $previous_owner = $this->getDefaultAttendee();
        $this->insertExtraQuestionAnswer($previous_owner, $company, 'Acme, Inc.');
        $this->insertExtraQuestionAnswer($previous_owner, $diet, $diet_value);

        $ticket = $previous_owner->getTickets()->first();
        $values = SerializerRegistry::getInstance()
            ->getSerializer($ticket, SerializerRegistry::SerializerType_CSV)
            ->serialize(null, [], [], [
                'ticket_questions' => [$company, $diet],
                'answers_by_owner' => [$previous_owner->getId() => [
                    $company->getId() => 'Acme, Inc.',
                    $diet->getId() => $diet_value,
                ]],
            ]);

        // the export round-trip reassigns the ticket by editing the attendee columns; the answer
        // cells still hold the previous owner's answers, except the one the admin rewrote
        $row = array_filter
        (
            $values,
            fn($column) => in_array($column, ['number', 'attendee_email', 'attendee_first_name', 'attendee_last_name'])
                || str_starts_with($column, 'extra_question:'),
            ARRAY_FILTER_USE_KEY
        );
        $new_owner_email = sprintf('new.owner+%s@nowhere.com', uniqid());
        $row['attendee_email'] = $new_owner_email;
        $row['attendee_first_name'] = 'New';
        $row['attendee_last_name'] = 'Owner';
        $row['extra_question:Company Name'] = 'Globex';

        $service = $this->buildTicketDataImportService(CSVExporter::getInstance()->export([$row]));
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $new_owner = $ticket->getOwner();
        $this->assertEquals($new_owner_email, $new_owner->getEmail());
        // typed by the admin: applied
        $this->assertEquals('Globex', $new_owner->getExtraQuestionAnswerByQuestion($company)->getValue());
        // left as exported: the previous owner's answer, not the new owner's
        $this->assertNull($new_owner->getExtraQuestionAnswerByQuestion($diet));
        $this->assertEquals('Acme, Inc.', $previous_owner->getExtraQuestionAnswerByQuestion($company)->getValue());
        $this->assertEquals($diet_value, $previous_owner->getExtraQuestionAnswerByQuestion($diet)->getValue());
    }

    public function testImportTicketDataSkipsExtraQuestionColumnSharedByAnotherColumn()
    {
        Queue::fake();

        // both labels transliterate to "??"; the order scoped question can not take an attendee
        // answer, so the column resolves to the ticket question, but the row only holds the
        // last cell, which belongs to the order scoped question
        $question = $this->insertOrderExtraQuestion
        (
            '饮食',
            ExtraQuestionTypeConstants::TextQuestionType,
            [],
            SummitOrderExtraQuestionTypeConstants::TicketQuestionUsage
        );
        $this->insertOrderExtraQuestion
        (
            '尺码',
            ExtraQuestionTypeConstants::TextQuestionType,
            [],
            SummitOrderExtraQuestionTypeConstants::OrderQuestionUsage
        );

        $unassigned = $this->getUnassignedTicket();
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,extra_question:饮食,extra_question:尺码
{$unassigned->getNumber()},new.attendee@nowhere.com,New,Attendee,Vegan,XL
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $new_attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($new_attendee);
        $this->assertNull($new_attendee->getExtraQuestionAnswerByQuestion($question));
    }

    public function testImportTicketDataLegacyBadgeFeatureColumnIsNotAnotherFeaturesColumn()
    {
        Queue::fake();

        $vip = new SummitBadgeFeatureType();
        $vip->setName('VIP');
        self::$summit->addFeatureType($vip);

        // a feature literally named like VIP's canonical column: its own canonical column is
        // "badge_feature:badge_feature:VIP", and the legacy bare-name fallback must not read VIP's
        $prefixed = new SummitBadgeFeatureType();
        $prefixed->setName('badge_feature:VIP');
        self::$summit->addFeatureType($prefixed);

        $ticket = $this->getUnassignedTicket();
        self::$em->persist(self::$summit);
        self::$em->flush();

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,badge_type_name,badge_feature:VIP
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,BADGE TYPE1,1
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $feature_names = [];
        foreach ($ticket->getBadge()->getFeatures() as $feature) {
            $feature_names[] = $feature->getName();
        }
        $this->assertEquals(['VIP'], $feature_names);
    }

    public function testTicketCSVExportChoiceLabelledLikeAnotherChoiceIsNotImportedAsThatChoice()
    {
        Queue::fake();

        // the API only keeps names unique among names and labels among labels, so choice A
        // can be labelled with choice B's name
        $question = $this->insertOrderExtraQuestion('Seat', ExtraQuestionTypeConstants::RadioButtonListQuestionType);
        $a = new ExtraQuestionTypeValue();
        $a->setValue('a');
        $a->setLabel('b');
        $question->addValue($a);
        $b = new ExtraQuestionTypeValue();
        $b->setValue('b');
        $b->setLabel('Bee');
        $question->addValue($b);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $attendee = $this->getDefaultAttendee();
        $ticket = $attendee->getTickets()->first();

        $values = SerializerRegistry::getInstance()
            ->getSerializer($ticket, SerializerRegistry::SerializerType_CSV)
            ->serialize(null, [], [], [
                'ticket_questions' => [$question],
                'answers_by_owner' => [$attendee->getId() => [$question->getId() => strval($a->getId())]],
            ]);

        $question_column = 'extra_question:Seat';
        $this->assertEquals('b', $values[$question_column]);

        $unassigned = $this->getUnassignedTicket();
        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,{$question_column}
{$unassigned->getNumber()},new.attendee@nowhere.com,New,Attendee,{$values[$question_column]}
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        $new_attendee = App::make(ISummitAttendeeRepository::class)
            ->getBySummitAndEmail(self::$summit, 'new.attendee@nowhere.com');
        $this->assertNotNull($new_attendee);
        // "b" is A's label and B's name: refusing it beats filing the answer under B
        $this->assertNull($new_attendee->getExtraQuestionAnswerByQuestion($question));
    }

    public function testImportTicketDataEditedListCellWithUnresolvableTokenLeavesAnswerUnchanged()
    {
        Queue::fake();

        self::$summit->setAllowUpdateAttendeeExtraQuestions(true);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $diet = $this->insertOrderExtraQuestion
        (
            'Diet',
            ExtraQuestionTypeConstants::CheckBoxListQuestionType,
            ['Vegan', 'Nuts, Gluten free', 'Kosher']
        );
        // "b" is choice A's label and choice B's name
        $extras = $this->insertOrderExtraQuestion('Extras', ExtraQuestionTypeConstants::CheckBoxListQuestionType);
        foreach ([['a', 'b'], ['b', 'Bee'], ['c', 'Sea']] as [$name, $label]) {
            $choice = new ExtraQuestionTypeValue();
            $choice->setValue($name);
            $choice->setLabel($label);
            $extras->addValue($choice);
        }
        self::$em->persist(self::$summit);
        self::$em->flush();

        $diet_ids = [$diet->getValueByName('Vegan')->getId(), $diet->getValueByName('Nuts, Gluten free')->getId()];
        sort($diet_ids);
        $diet_value = implode(',', $diet_ids);
        $extras_ids = [$extras->getValueByName('b')->getId(), $extras->getValueByName('c')->getId()];
        sort($extras_ids);
        $extras_value = implode(',', $extras_ids);

        $attendee = $this->getDefaultAttendee();
        Cache::forget(sprintf("SummitAttendee.canChangeAnswerValue.%s", $attendee->getId()));
        $this->insertExtraQuestionAnswer($attendee, $diet, $diet_value);
        $this->insertExtraQuestionAnswer($attendee, $extras, $extras_value);

        $ticket = $attendee->getTickets()->first();
        $values = SerializerRegistry::getInstance()
            ->getSerializer($ticket, SerializerRegistry::SerializerType_CSV)
            ->serialize(null, [], [], [
                'ticket_questions' => [$diet, $extras],
                'answers_by_owner' => [$attendee->getId() => [
                    $diet->getId() => $diet_value,
                    $extras->getId() => $extras_value,
                ]],
            ]);
        $row = array_filter
        (
            $values,
            fn($column) => in_array($column, ['number', 'attendee_email']) || str_starts_with($column, 'extra_question:'),
            ARRAY_FILTER_USE_KEY
        );
        // the admin adds a choice to each exported cell; one token of each cell can not be told
        // apart: "Nuts- Gluten free" is the export's rewrite of a label, "b" is ambiguous
        $row['extra_question:Diet'] .= '|Kosher';
        $row['extra_question:Extras'] = 'Sea|b';
        $csv_content = CSVExporter::getInstance()->export([$row]);
        $this->assertStringContainsString('Vegan|Nuts- Gluten free|Kosher', $csv_content);

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        // saving the tokens that did resolve would silently drop a stored choice
        $this->assertEquals($diet_value, $attendee->getExtraQuestionAnswerByQuestion($diet)->getValue());
        $this->assertEquals($extras_value, $attendee->getExtraQuestionAnswerByQuestion($extras)->getValue());
    }

    public function testImportTicketDataCreatesBadgeWhenTicketHasNone()
    {
        Queue::fake();

        // on a summit with a default badge type a badge-less ticket can not exist:
        // SummitTicketType::getBadgeType falls back to the summit default, so applyTo
        // always builds a badge at setTicketType time. Use the second fixture summit
        // ( no badge types, hence no default ) — the real world case this covers.

        // the ticket-assignment email dispatched on the reassign path hard-requires a
        // support email on the summit; summit2's fixture does not set one
        self::$summit2->setSupportEmail('summit2@test.com');

        $badge_type = new SummitBadgeType();
        $badge_type->setName('VIP BADGE');
        $badge_type->setDescription('VIP BADGE');
        self::$summit2->addBadgeType($badge_type); // deliberately NOT the default

        $ticket_type = new SummitTicketType();
        $ticket_type->setName('NO BADGE TICKET TYPE');
        $ticket_type->setCost(100);
        $ticket_type->setCurrency('USD');
        $ticket_type->setQuantity2Sell(10);
        $ticket_type->setAudience(SummitTicketType::Audience_All);
        self::$summit2->addTicketType($ticket_type);

        $order = new SummitOrder();
        $order->setOwner(self::$defaultMember);
        $order->setSummit(self::$summit2);
        self::$summit2->addOrder($order);

        $ticket = new SummitAttendeeTicket();
        $ticket->setTicketType($ticket_type);
        $ticket->activate();
        $order->addTicket($ticket);
        $order->setPaid();
        $order->generateNumber();
        $ticket->generateNumber();
        $ticket->generateQRCode();

        self::$em->persist(self::$summit2);
        self::$em->flush();

        $this->assertFalse($ticket->hasBadge());

        $csv_content = <<<CSV
number,attendee_email,attendee_first_name,attendee_last_name,badge_type_name
{$ticket->getNumber()},new.attendee@nowhere.com,New,Attendee,VIP BADGE
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        $service->processTicketData(self::$summit2->getId(), 'tickets.csv');

        $this->assertTrue($ticket->hasBadge());
        $this->assertEquals('VIP BADGE', $ticket->getBadge()->getType()->getName());
    }

    public function testUpdateTicketReassignmentRegeneratesBadgeQRCode(){

        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);
        $ticket = $attendee->getTickets()->first();
        $this->assertNotNull($ticket);
        $this->assertTrue($ticket->hasBadge());
        $badge_id = $ticket->getBadge()->getId();

        $summit_id        = self::$summit->getId();
        $member2_email    = self::$member2->getEmail();
        $member2_first    = self::$member2->getFirstName();
        $member2_last     = self::$member2->getLastName();
        $member2_fullname = self::$member2->getFullName();
        $default_email    = self::$defaultMember->getEmail();

        // clear the identity map so the service performs a genuinely fresh load,
        // matching how a real HTTP request behaves.
        EntityManager::clear();

        $summit = EntityManager::getRepository(Summit::class)->find($summit_id);

        // the fixture (InsertSummitTestData) reuses one SummitAttendeeBadge PHP object
        // across several tickets, so only the LAST ticket it was attached to is the one
        // actually persisted as this badge's TicketID in the DB - resolve the real
        // ticket (and its order) via the badge's own association rather than trusting
        // attendee->getTickets()->first().
        $real_ticket = EntityManager::getRepository(SummitAttendeeBadge::class)->find($badge_id)->getTicket();
        $ticket_id   = $real_ticket->getId();
        $order_id    = $real_ticket->getOrder()->getId();

        $payload = [
            'attendee_email'      => $member2_email,
            'attendee_first_name' => $member2_first,
            'attendee_last_name'  => $member2_last,
        ];

        $service = App::make(ISummitOrderService::class);
        $service->updateTicket($summit, $order_id, $ticket_id, $payload);

        EntityManager::clear();
        $badge = EntityManager::getRepository(SummitAttendeeBadge::class)->find($badge_id);
        $qr_code = $badge->getQRCode();
        $this->assertNotEmpty($qr_code);
        $decoded = SummitAttendeeBadge::parseQRCode(SummitAttendeeBadge::decodeQRCodeFor($summit, $qr_code));

        $this->assertEquals($member2_email, $decoded['owner_email']);
        $this->assertEquals($member2_fullname, $decoded['owner_fullname']);
        $this->assertNotEquals($default_email, $decoded['owner_email']);
    }

    public function testUpdateTicketBadgeTypeChangeDoesNotDuplicateBadge(){

        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);
        $ticket = $attendee->getTickets()->first();
        $this->assertNotNull($ticket);
        $this->assertTrue($ticket->hasBadge());
        $badge_id = $ticket->getBadge()->getId();

        $new_badge_type = new SummitBadgeType();
        $new_badge_type->setName('NEW BADGE TYPE');
        $new_badge_type->setDescription('NEW BADGE TYPE DESCRIPTION');
        self::$summit->addBadgeType($new_badge_type);
        self::$em->persist(self::$summit);
        self::$em->flush();
        $new_badge_type_id = $new_badge_type->getId();

        $summit_id = self::$summit->getId();

        // see comment in testUpdateTicketReassignmentRegeneratesBadgeQRCode: resolve the
        // real ticket/order via the badge's own association, not collection order.
        EntityManager::clear();
        $summit      = EntityManager::getRepository(Summit::class)->find($summit_id);
        $real_ticket = EntityManager::getRepository(SummitAttendeeBadge::class)->find($badge_id)->getTicket();
        $ticket_id   = $real_ticket->getId();
        $ticket_number = $real_ticket->getNumber();
        $order_id    = $real_ticket->getOrder()->getId();

        $service = App::make(ISummitOrderService::class);
        $service->updateTicket($summit, $order_id, $ticket_id, ['badge_type_id' => $new_badge_type_id]);

        EntityManager::clear();

        // exactly one badge row for this ticket - the pre-existing badge was reused,
        // not shadowed by a second inserted row
        $badge_count = EntityManager::getRepository(SummitAttendeeBadge::class)
            ->createQueryBuilder('b')
            ->select('COUNT(b.id)')
            ->innerJoin('b.ticket', 't')
            ->where('t.number = :ticket_number')
            ->setParameter('ticket_number', $ticket_number)
            ->getQuery()
            ->getSingleScalarResult();
        $this->assertEquals(1, $badge_count);

        $badge = EntityManager::getRepository(SummitAttendeeBadge::class)->getBadgeByTicketNumber($ticket_number);
        $this->assertNotNull($badge);
        $this->assertEquals($badge_id, $badge->getId());
        $this->assertEquals('NEW BADGE TYPE', $badge->getType()->getName());
    }

    /**
     * Resolves the real ticket of the default attendee (see the fixture note in
     * testUpdateTicketReassignmentRegeneratesBadgeQRCode) and primes the sold counters:
     * fixture tickets are created without SummitTicketType::sell(), so the old type is
     * sold once (unless $sell_old_type is false, i.e. a counter already out of sync) to make a decrement observable.
     * @return array [summit_id, order_id, ticket_id, old_type_id, new_type_id]
     */
    private function prepareTicketTypeChange(int $new_type_quantity_2_sell = 100, int $new_type_sold = 0, bool $sell_old_type = true): array
    {
        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);
        $badge_id = $attendee->getTickets()->first()->getBadge()->getId();

        $summit_id = self::$summit->getId();

        $real_ticket = EntityManager::getRepository(SummitAttendeeBadge::class)->find($badge_id)->getTicket();
        $ticket_id   = $real_ticket->getId();
        $order_id    = $real_ticket->getOrder()->getId();
        $old_type    = $real_ticket->getTicketType();
        $new_type    = self::$default_ticket_type_2;
        $this->assertNotEquals($old_type->getId(), $new_type->getId());

        if ($sell_old_type) $old_type->sell(1);
        $new_type->setQuantity2Sell($new_type_quantity_2_sell);
        if ($new_type_sold > 0) $new_type->sell($new_type_sold);
        self::$em->persist($old_type);
        self::$em->persist($new_type);
        self::$em->flush();

        $ids = [$summit_id, $order_id, $ticket_id, $old_type->getId(), $new_type->getId()];
        EntityManager::clear();
        return $ids;
    }

    public function testUpdateTicketTypeChangeMovesSoldCounter()
    {
        Queue::fake();
        list($summit_id, $order_id, $ticket_id, $old_type_id, $new_type_id) = $this->prepareTicketTypeChange();

        $summit = EntityManager::getRepository(Summit::class)->find($summit_id);
        App::make(ISummitOrderService::class)
            ->updateTicket($summit, $order_id, $ticket_id, ['ticket_type_id' => $new_type_id]);

        EntityManager::clear();
        $ticket = EntityManager::getRepository(SummitAttendeeTicket::class)->find($ticket_id);
        $this->assertEquals($new_type_id, $ticket->getTicketTypeId());
        $this->assertEquals(0, EntityManager::getRepository(SummitTicketType::class)->find($old_type_id)->getQuantitySold());
        $this->assertEquals(1, EntityManager::getRepository(SummitTicketType::class)->find($new_type_id)->getQuantitySold());
    }

    public function testUpdateTicketTypeChangeWithOldCounterAlreadyAtZeroStillMovesTheTicket()
    {
        Queue::fake();
        list($summit_id, $order_id, $ticket_id, $old_type_id, $new_type_id) = $this->prepareTicketTypeChange(100, 0, false);

        $summit = EntityManager::getRepository(Summit::class)->find($summit_id);
        App::make(ISummitOrderService::class)
            ->updateTicket($summit, $order_id, $ticket_id, ['ticket_type_id' => $new_type_id]);

        EntityManager::clear();
        $ticket = EntityManager::getRepository(SummitAttendeeTicket::class)->find($ticket_id);
        $this->assertEquals($new_type_id, $ticket->getTicketTypeId());
        $this->assertEquals(0, EntityManager::getRepository(SummitTicketType::class)->find($old_type_id)->getQuantitySold());
        $this->assertEquals(1, EntityManager::getRepository(SummitTicketType::class)->find($new_type_id)->getQuantitySold());
    }

    public function testUpdateTicketSameTypeLeavesSoldCounterUntouched()
    {
        Queue::fake();
        list($summit_id, $order_id, $ticket_id, $old_type_id) = $this->prepareTicketTypeChange();

        $summit = EntityManager::getRepository(Summit::class)->find($summit_id);
        App::make(ISummitOrderService::class)
            ->updateTicket($summit, $order_id, $ticket_id, ['ticket_type_id' => $old_type_id]);

        EntityManager::clear();
        $this->assertEquals(1, EntityManager::getRepository(SummitTicketType::class)->find($old_type_id)->getQuantitySold());
    }

    public function testUpdateTicketToSoldOutTypeFailsAndLeavesCountersUntouched()
    {
        Queue::fake();
        list($summit_id, $order_id, $ticket_id, $old_type_id, $new_type_id) = $this->prepareTicketTypeChange(1, 1);

        $summit = EntityManager::getRepository(Summit::class)->find($summit_id);
        try {
            App::make(ISummitOrderService::class)
                ->updateTicket($summit, $order_id, $ticket_id, ['ticket_type_id' => $new_type_id]);
            $this->fail('Moving a ticket to a sold out ticket type should be rejected.');
        } catch (ValidationException $ex) {
            // expected
        }

        EntityManager::clear();
        $ticket = EntityManager::getRepository(SummitAttendeeTicket::class)->find($ticket_id);
        $this->assertEquals($old_type_id, $ticket->getTicketTypeId());
        $this->assertEquals(1, EntityManager::getRepository(SummitTicketType::class)->find($old_type_id)->getQuantitySold());
        $this->assertEquals(1, EntityManager::getRepository(SummitTicketType::class)->find($new_type_id)->getQuantitySold());
    }

    /**
     * The revocation email is deduplicated per attendee email with a 10 minutes cache key
     * (SummitAttendee::dispatchRevocationTicketEmail); the test cache driver is not reset between
     * tests, so the key must be cleared for the Queue assertions below to be meaningful.
     */
    private function forgetRevocationEmailDedup(string $email): void
    {
        Cache::forget(sprintf("%s_revoke_ticket", md5($email)));
    }

    public function testUpdateTicketReassignmentToSoldOutTypeDoesNotSendRevocationEmail()
    {
        Queue::fake();
        $old_owner_email = self::$defaultMember->getEmail();
        $new_owner_email = self::$member2->getEmail();
        $this->forgetRevocationEmailDedup($old_owner_email);
        list($summit_id, $order_id, $ticket_id, $old_type_id, $new_type_id) = $this->prepareTicketTypeChange(1, 1);

        $summit = EntityManager::getRepository(Summit::class)->find($summit_id);
        try {
            App::make(ISummitOrderService::class)->updateTicket($summit, $order_id, $ticket_id, [
                'attendee_email' => $new_owner_email,
                'ticket_type_id' => $new_type_id,
            ]);
            $this->fail('Moving a ticket to a sold out ticket type should be rejected.');
        } catch (ValidationException $ex) {
            // expected
        }

        // the whole update rolled back: the former owner must not be told the ticket was revoked
        Queue::assertNotPushed(RevocationTicketEmail::class);

        EntityManager::clear();
        $ticket = EntityManager::getRepository(SummitAttendeeTicket::class)->find($ticket_id);
        $this->assertEquals($old_type_id, $ticket->getTicketTypeId());
        $this->assertEquals($old_owner_email, $ticket->getOwner()->getEmail());
    }

    public function testUpdateTicketReassignmentWithTypeChangeSendsRevocationEmailAfterCommit()
    {
        Queue::fake();
        $old_owner_email = self::$defaultMember->getEmail();
        $new_owner_email = self::$member2->getEmail();
        $this->forgetRevocationEmailDedup($old_owner_email);
        list($summit_id, $order_id, $ticket_id, , $new_type_id) = $this->prepareTicketTypeChange();

        $summit = EntityManager::getRepository(Summit::class)->find($summit_id);
        App::make(ISummitOrderService::class)->updateTicket($summit, $order_id, $ticket_id, [
            'attendee_email' => $new_owner_email,
            'ticket_type_id' => $new_type_id,
        ]);

        // the email must go to the former owner even though, once committed, the ticket belongs to the new one
        Queue::assertPushed(RevocationTicketEmail::class, function (RevocationTicketEmail $job) use ($old_owner_email) {
            $prop = new \ReflectionProperty(\App\Jobs\Emails\AbstractEmailJob::class, 'to_email');
            $prop->setAccessible(true);
            return $prop->getValue($job) === $old_owner_email;
        });

        EntityManager::clear();
        $ticket = EntityManager::getRepository(SummitAttendeeTicket::class)->find($ticket_id);
        $this->assertEquals($new_type_id, $ticket->getTicketTypeId());
        $this->assertEquals($new_owner_email, $ticket->getOwner()->getEmail());
    }

    public function testAddTicketsCommitsAcrossNestedTransaction()
    {
        $service = App::make(ISummitOrderService::class);

        $order = self::$summit->getOrders()[0];
        $order_id = $order->getId();
        $initial_ticket_count = $order->getTickets()->count();

        $result = $service->addTickets(self::$summit, $order_id, [
            'ticket_type_id' => self::$default_ticket_type->getId(),
            'ticket_qty' => 2,
        ]);

        $this->assertEquals($initial_ticket_count + 2, $result->getTickets()->count());

        self::$em->clear();

        $reFetched = self::$em->find(SummitOrder::class, $order_id);
        $this->assertNotNull($reFetched);
        $this->assertEquals($initial_ticket_count + 2, $reFetched->getTickets()->count());
    }

    public function testCreateOfflineOrderCommitsAcrossNestedAndSequentialRootTransactions()
    {
        $service = App::make(ISummitOrderService::class);

        $owner_email = sprintf('offline-order-%s@test.com', uniqid());

        $payload = [
            'owner_email' => $owner_email,
            'owner_first_name' => 'Offline',
            'owner_last_name' => 'Buyer',
            'ticket_type_id' => self::$default_ticket_type->getId(),
            'ticket_qty' => 1,
        ];

        $order = $service->createOfflineOrder(self::$summit, $payload);
        $order_id = $order->getId();

        $this->assertTrue($order->isPaid());
        $this->assertEquals(1, $order->getTickets()->count());
        $ticket = $order->getFirstTicket();
        $this->assertNotNull($ticket);
        $owner = $ticket->getOwner();
        $this->assertNotNull($owner);
        $this->assertEquals($owner_email, $owner->getEmail());

        self::$em->clear();

        $reFetched = self::$em->find(SummitOrder::class, $order_id);
        $this->assertNotNull($reFetched);
        $this->assertTrue($reFetched->isPaid());
        $this->assertEquals(1, $reFetched->getTickets()->count());
        $reFetchedTicket = $reFetched->getFirstTicket();
        $this->assertNotNull($reFetchedTicket);
        $reFetchedOwner = $reFetchedTicket->getOwner();
        $this->assertNotNull($reFetchedOwner);
        $this->assertEquals($owner_email, $reFetchedOwner->getEmail());
    }

    public function testCreateTicketsForOrderRollsBackEntireChainOnInvalidPromoCode()
    {
        $service = App::make(ISummitOrderService::class);

        $order = self::$summit->getOrders()[0];
        $order_id = $order->getId();
        $initial_ticket_count = $order->getTickets()->count();
        $ticket_type_id = self::$default_ticket_type->getId();
        $initial_quantity_sold = self::$default_ticket_type->getQuantitySold();
        $bogus_promo_code = 'DOES-NOT-EXIST-' . uniqid();

        try {
            $service->addTickets(self::$summit, $order_id, [
                'ticket_type_id' => $ticket_type_id,
                'ticket_qty' => 1,
                'promo_code' => $bogus_promo_code,
            ]);
            $this->fail('Expected EntityNotFoundException was not thrown');
        } catch (EntityNotFoundException $ex) {
            $this->assertStringContainsString('Promo code', $ex->getMessage());
        }

        self::$em->clear();

        $reFetched = self::$em->find(SummitOrder::class, $order_id);
        $this->assertNotNull($reFetched);
        $this->assertEquals($initial_ticket_count, $reFetched->getTickets()->count());

        // proves the SummitTicketType::sell(1) mutation made before the promo-code
        // lookup threw was rolled back too, not just the order's ticket collection
        $reFetchedTicketType = self::$em->find(SummitTicketType::class, $ticket_type_id);
        $this->assertNotNull($reFetchedTicketType);
        $this->assertEquals($initial_quantity_sold, $reFetchedTicketType->getQuantitySold());
    }

    public function testCreateOfflineOrderRollsBackEntireChainOnMissingDefaultBadgeType()
    {
        $service = App::make(ISummitOrderService::class);
        $attendee_repository = App::make(ISummitAttendeeRepository::class);

        $badge_type_id = $this->disableDefaultBadgeType();

        $owner_email = sprintf('offline-order-badge-fail-%s@test.com', uniqid());

        $payload = [
            'owner_email' => $owner_email,
            'owner_first_name' => 'Offline',
            'owner_last_name' => 'BadgeFail',
            'ticket_type_id' => self::$default_ticket_type->getId(),
            'ticket_qty' => 1,
        ];

        try {
            $service->createOfflineOrder(self::$summit, $payload);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('default badge type', $ex->getMessage());
        } finally {
            $this->restoreDefaultBadgeType($badge_type_id);
        }

        self::$em->clear();

        $attendee = $attendee_repository->getBySummitAndEmail(self::$summit, $owner_email);
        $this->assertNull($attendee);
    }

    /**
     * processTicketData() must follow the importer's log-and-skip posture (skills/laravel-api.md
     * "CSV Import/Export Conventions" in the FN knowledge vault): a bad row is caught, logged, and
     * skipped, never aborts the rest of the file. Row 1 fails for a row-specific reason (its ticket
     * type has zero remaining capacity), independent of row 2, which uses a ticket type with normal
     * capacity. This proves both halves of the contract: the failing row doesn't propagate out of
     * processTicketData() (no exception), and it doesn't block row 2 from being attempted and
     * committed - not just that "nothing throws" for the same summit-wide reason.
     */
    public function testProcessTicketDataSkipsFailingRowsAndContinuesProcessingRemainingRows()
    {
        $attendee_repository = App::make(ISummitAttendeeRepository::class);

        $email1 = sprintf('csv-import-row1-%s@test.com', uniqid());
        $email2 = sprintf('csv-import-row2-%s@test.com', uniqid());

        $exhausted_ticket_type = new SummitTicketType();
        $exhausted_ticket_type->setName('SOLD OUT TICKET TYPE');
        $exhausted_ticket_type->setCost(100);
        $exhausted_ticket_type->setCurrency('USD');
        $exhausted_ticket_type->setQuantity2Sell(1);
        $exhausted_ticket_type->setAudience(SummitTicketType::Audience_All);
        self::$summit->addTicketType($exhausted_ticket_type);
        self::$em->persist(self::$summit);
        self::$em->flush();
        // consume the only seat so row 1's sell() call fails on capacity, not on a summit-wide toggle
        $exhausted_ticket_type->sell(1);
        self::$em->flush();

        $bad_ticket_type_id = $exhausted_ticket_type->getId();
        $good_ticket_type_id = self::$default_ticket_type->getId();

        $csv_content = <<<CSV
attendee_email,attendee_first_name,attendee_last_name,ticket_type_id
{$email1},CSV,RowOne,{$bad_ticket_type_id}
{$email2},CSV,RowTwo,{$good_ticket_type_id}
CSV;

        $service = $this->buildTicketDataImportService($csv_content);
        // must not throw: a bad row is logged and skipped, not fatal to the whole file
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        self::$em->clear();

        $attendee1 = $attendee_repository->getBySummitAndEmail(self::$summit, $email1);
        $attendee2 = $attendee_repository->getBySummitAndEmail(self::$summit, $email2);
        $this->assertNull($attendee1);
        $this->assertNotNull($attendee2);
    }

    /**
     * Volume happy path: every row of a 20-row CSV is valid, so all 20 attendees
     * (each with its ticket) must exist afterwards and the source file must be
     * deleted - a fully-processed import leaves nothing to reconcile.
     */
    public function testProcessTicketDataImportsAllRowsWhenEveryRowIsValid()
    {
        $attendee_repository = App::make(ISummitAttendeeRepository::class);

        $bulk_type = new SummitTicketType();
        $bulk_type->setName('BULK OK TICKET TYPE');
        $bulk_type->setCost(100);
        $bulk_type->setCurrency('USD');
        $bulk_type->setQuantity2Sell(50);
        $bulk_type->setAudience(SummitTicketType::Audience_All);
        self::$summit->addTicketType($bulk_type);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $uid = uniqid();
        $emails = [];
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $email = sprintf('csv-bulk-ok-%02d-%s@test.com', $i, $uid);
            $emails[] = $email;
            $rows[] = sprintf('%s,CSV,Row%02d,%d', $email, $i, $bulk_type->getId());
        }
        $csv_content = "attendee_email,attendee_first_name,attendee_last_name,ticket_type_id\n" . implode("\n", $rows);

        $file_deleted = false;
        $download_strategy = Mockery::mock(IFileDownloadStrategy::class);
        $download_strategy->shouldReceive('exists')->andReturn(true);
        $download_strategy->shouldReceive('get')->andReturn($csv_content);
        $download_strategy->shouldReceive('getDriver')->andReturn('mock');
        $download_strategy->shouldReceive('delete')->andReturnUsing(function () use (&$file_deleted) {
            $file_deleted = true;
        });

        $service = $this->buildTicketDataImportService($csv_content, $download_strategy);
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        self::$em->clear();

        foreach ($emails as $email) {
            $attendee = $attendee_repository->getBySummitAndEmail(self::$summit, $email);
            $this->assertNotNull($attendee, sprintf('Attendee %s should have been imported', $email));
            $this->assertCount(1, $attendee->getTickets(), sprintf('Attendee %s should have exactly one ticket', $email));
        }
        $this->assertTrue($file_deleted, 'A fully-processed import must delete its source file');
    }

    /**
     * Volume mixed outcome: 20 rows where 15 fail (sold-out ticket type - sell()
     * throws, the row's transaction rolls back fully) interleaved with 5 valid
     * rows. The 5 valid rows must import with their tickets, the 15 failing rows
     * must leave no attendee behind, and the file is still deleted: a KNOWN
     * per-row failure (logged and skipped) is not an unknown outcome, so there
     * is nothing to reconcile against the DB.
     */
    public function testProcessTicketDataImportsOnlyValidRowsWhenMostRowsFail()
    {
        $attendee_repository = App::make(ISummitAttendeeRepository::class);

        $good_type = new SummitTicketType();
        $good_type->setName('BULK MIXED OK TICKET TYPE');
        $good_type->setCost(100);
        $good_type->setCurrency('USD');
        $good_type->setQuantity2Sell(50);
        $good_type->setAudience(SummitTicketType::Audience_All);
        self::$summit->addTicketType($good_type);

        $sold_out_type = new SummitTicketType();
        $sold_out_type->setName('BULK MIXED SOLD OUT TICKET TYPE');
        $sold_out_type->setCost(100);
        $sold_out_type->setCurrency('USD');
        $sold_out_type->setQuantity2Sell(1);
        $sold_out_type->setAudience(SummitTicketType::Audience_All);
        self::$summit->addTicketType($sold_out_type);
        self::$em->persist(self::$summit);
        self::$em->flush();
        // consume the only seat so every row using this type fails on capacity
        $sold_out_type->sell(1);
        self::$em->flush();

        $uid = uniqid();
        $good_emails = [];
        $bad_emails = [];
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            // every 4th row is valid (positions 4, 8, 12, 16, 20): failures happen
            // both before and after each success, proving order independence
            $is_good = ($i % 4 === 0);
            $email = sprintf('csv-bulk-mix-%02d-%s@test.com', $i, $uid);
            if ($is_good) $good_emails[] = $email; else $bad_emails[] = $email;
            $rows[] = sprintf('%s,CSV,Row%02d,%d', $email, $i, $is_good ? $good_type->getId() : $sold_out_type->getId());
        }
        $csv_content = "attendee_email,attendee_first_name,attendee_last_name,ticket_type_id\n" . implode("\n", $rows);

        $file_deleted = false;
        $download_strategy = Mockery::mock(IFileDownloadStrategy::class);
        $download_strategy->shouldReceive('exists')->andReturn(true);
        $download_strategy->shouldReceive('get')->andReturn($csv_content);
        $download_strategy->shouldReceive('getDriver')->andReturn('mock');
        $download_strategy->shouldReceive('delete')->andReturnUsing(function () use (&$file_deleted) {
            $file_deleted = true;
        });

        $service = $this->buildTicketDataImportService($csv_content, $download_strategy);
        // must not throw: 15 known failures are logged and skipped
        $service->processTicketData(self::$summit->getId(), 'tickets.csv');

        self::$em->clear();

        $this->assertCount(5, $good_emails);
        $this->assertCount(15, $bad_emails);
        foreach ($good_emails as $email) {
            $attendee = $attendee_repository->getBySummitAndEmail(self::$summit, $email);
            $this->assertNotNull($attendee, sprintf('Valid row attendee %s should have been imported', $email));
            $this->assertCount(1, $attendee->getTickets(), sprintf('Attendee %s should have exactly one ticket', $email));
        }
        foreach ($bad_emails as $email) {
            $this->assertNull(
                $attendee_repository->getBySummitAndEmail(self::$summit, $email),
                sprintf('Failing row attendee %s should have been fully rolled back', $email)
            );
        }
        $this->assertTrue($file_deleted, 'Known per-row failures must not block the source file deletion');
    }

    public function testAddTicketsRollsBackEntireChainOnMissingDefaultBadgeType()
    {
        $service = App::make(ISummitOrderService::class);

        $order = self::$summit->getOrders()[0];
        $order_id = $order->getId();
        $initial_ticket_count = $order->getTickets()->count();

        $badge_type_id = $this->disableDefaultBadgeType();

        try {
            $service->addTickets(self::$summit, $order_id, [
                'ticket_type_id' => self::$default_ticket_type->getId(),
                'ticket_qty' => 1,
            ]);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('default badge type', $ex->getMessage());
        } finally {
            $this->restoreDefaultBadgeType($badge_type_id);
        }

        self::$em->clear();

        $reFetched = self::$em->find(SummitOrder::class, $order_id);
        $this->assertNotNull($reFetched);
        $this->assertEquals($initial_ticket_count, $reFetched->getTickets()->count());
    }

    public function testRequestRefundOrderRollsBackEntireChainWhenOneTicketIsFree()
    {
        Queue::fake();
        Config::set('registration.admin_email', 'admin@test.com');

        $service = App::make(ISummitOrderService::class);

        // Summit::canEmitRefundRequests() requires a future refund-request deadline;
        // InsertSummitTestData does not set one by default.
        self::$summit->setRegistrationAllowedRefundRequestTillDate(new \DateTime('+1 day', new \DateTimeZone('UTC')));

        $order = self::$summit->getOrders()[0];
        $order_id = $order->getId();
        $tickets = $order->getTickets();
        $this->assertGreaterThanOrEqual(2, $tickets->count());

        $refundableTicket = $tickets[0];
        $freeTicket = $tickets[1];
        $refundableTicketId = $refundableTicket->getId();
        $freeTicketId = $freeTicket->getId();

        // isPaid() is a pure status flag (set by SummitOrder::setPaid() on every ticket),
        // independent of cost - setRawCost(0.0) makes this ticket free without affecting
        // its already-paid status, so it still enters requestRefundOrder's loop.
        $freeTicket->setRawCost(0.0);

        // InsertSummitTestData sets the order's owner via SummitOrder::setOwner() only,
        // which does not populate Member's inverse summit_registration_orders collection;
        // requestRefundOrder() looks the order up via that collection with no self-healing
        // fallback (unlike updateMyOrder()), so add it explicitly.
        self::$defaultMember->addSummitRegistrationOrder($order);

        self::$em->persist($freeTicket);
        self::$em->persist(self::$defaultMember);
        self::$em->flush();

        try {
            $service->requestRefundOrder(self::$defaultMember, $order_id);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('free', $ex->getMessage());
        }

        self::$em->clear();

        $reFetchedRefundable = self::$em->find(SummitAttendeeTicket::class, $refundableTicketId);
        $reFetchedFree = self::$em->find(SummitAttendeeTicket::class, $freeTicketId);
        $this->assertNotNull($reFetchedRefundable);
        $this->assertNotNull($reFetchedFree);
        $this->assertEquals(0, $reFetchedRefundable->getRefundedRequests()->count());
        $this->assertEquals(0, $reFetchedFree->getRefundedRequests()->count());
    }

    // ---------------------------------------------------------------------
    // Slot release idempotency: a reservation slot must be released exactly
    // once per order, only while the order holds it, and only after the
    // payment gateway confirmed the PaymentIntent can no longer be charged.
    // ---------------------------------------------------------------------

    /**
     * Builds the service with every real dependency except the payment gateway.
     * The test summit has no active payment profile, so Summit::getPaymentGateWayPerApp
     * falls back to the default-profile strategy, which is where the mock is injected.
     */
    private function buildOrderServiceWithGateway(?IPaymentGatewayAPI $gateway): SummitOrderService
    {
        $strategy = Mockery::mock(IBuildDefaultPaymentGatewayProfileStrategy::class);
        if (is_null($gateway)) {
            $strategy->shouldReceive('build')->andReturnNull();
        } else {
            $profile = Mockery::mock(PaymentGatewayProfile::class);
            $profile->shouldReceive('buildPaymentGatewayApi')->andReturn($gateway);
            $strategy->shouldReceive('build')->andReturn($profile);
        }

        return new SummitOrderService(
            App::make(ISummitTicketTypeRepository::class),
            App::make(IMemberRepository::class),
            App::make(ISummitRegistrationPromoCodeRepository::class),
            App::make(\models\summit\ISummitPromoCodeMemberReservationRepository::class),
            App::make(ISummitAttendeeRepository::class),
            App::make(ISummitOrderRepository::class),
            App::make(ISummitAttendeeTicketRepository::class),
            App::make(ISummitAttendeeBadgeRepository::class),
            App::make(ISummitRepository::class),
            App::make(ISummitAttendeeBadgePrintRuleRepository::class),
            App::make(IMemberService::class),
            $strategy,
            Mockery::mock(IFileUploadStrategy::class),
            Mockery::mock(IFileDownloadStrategy::class),
            App::make(ICompanyRepository::class),
            App::make(ITagRepository::class),
            App::make(ISummitRefundRequestRepository::class),
            App::make(ICompanyService::class),
            App::make(ITicketFinderStrategyFactory::class),
            App::make(ITransactionService::class),
            App::make(ILockManagerService::class),
            App::make(ISummitAttendeeCheckInLogService::class)
        );
    }

    /**
     * A gateway mock with Stripe-like status semantics. Tests add the
     * getCartStatus / abandonCart / isSuccessFullPayment expectations they need.
     */
    private function mockGateway(): Mockery\MockInterface
    {
        $gateway = Mockery::mock(IPaymentGatewayAPI::class);
        $gateway->shouldReceive('canAbandon')->andReturnUsing(
            fn(string $status) => in_array($status, ['requires_payment_method', 'requires_confirmation', 'requires_action'])
        );
        $gateway->shouldReceive('isSucceeded')->andReturnUsing(fn(string $status) => $status === 'succeeded');
        $gateway->shouldReceive('isDeclined')->andReturnUsing(fn(string $status) => $status === 'canceled');
        $gateway->shouldReceive('getPaymentDetailsInfo')->andReturn([]);
        return $gateway;
    }

    /**
     * An order service whose gateway accepts every order as is, so a reservation reaches
     * the last saga tasks without depending on the payment provider.
     */
    private function buildOrderServiceWithPassThroughGateway(): SummitOrderService
    {
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('preProcessOrder')->andReturnUsing(fn(SummitOrder $order) => $order);
        return $this->buildOrderServiceWithGateway($gateway);
    }

    private function createCappedTicketType(int $cap): SummitTicketType
    {
        $type = new SummitTicketType();
        $type->setName('SLOT RELEASE TICKET TYPE ' . uniqid());
        $type->setCost(100);
        $type->setCurrency('USD');
        $type->setQuantity2Sell($cap);
        $type->setAudience(SummitTicketType::Audience_All);
        self::$summit->addTicketType($type);
        self::$em->persist(self::$summit);
        self::$em->flush();
        return $type;
    }

    /**
     * An order holding exactly one slot of $type, counted the same way
     * ReserveTicketsTask counts it (SummitTicketType::sell).
     */
    private function createOrderHoldingSlot(SummitTicketType $type, ?string $cart_id): SummitOrder
    {
        $order = new SummitOrder();
        $order->setSummit(self::$summit);
        $order->setOwner(self::$defaultMember);
        $order->generateNumber();
        $order->generateHash();
        if (!is_null($cart_id)) {
            $order->setPaymentGatewayCartId($cart_id);
        }

        $ticket = new SummitAttendeeTicket();
        $ticket->setTicketType($type);
        $order->addTicket($ticket);
        $ticket->activate();
        $ticket->generateNumber();
        $ticket->generateQRCode();

        $type->sell(1);
        self::$summit->addOrder($order);
        self::$em->persist($order);
        self::$em->flush();
        return $order;
    }

    private function quantitySoldFromDb(int $type_id): int
    {
        self::$em->clear();
        return self::$em->find(SummitTicketType::class, $type_id)->getQuantitySold();
    }

    private function orderFromDb(int $order_id): SummitOrder
    {
        self::$em->clear();
        return self::$em->find(SummitOrder::class, $order_id);
    }

    /**
     * Simulates another PHP process cancelling $order and releasing its slot while
     * this process still holds the stale order entity in its identity map (what the
     * widget DELETE does to an order the cron loop listed a moment earlier). Only the
     * order stays stale: the ticket type is refreshed so the DB and memory counters
     * agree and a phantom release is observable as an extra decrement.
     */
    private function cancelOrderFromAnotherProcess(SummitOrder $order, SummitTicketType $type): void
    {
        DB::update('UPDATE SummitOrder SET Status = ? WHERE ID = ?', [IOrderConstants::CancelledStatus, $order->getId()]);
        DB::update('UPDATE SummitAttendeeTicket SET Status = ? WHERE OrderID = ?', [IOrderConstants::CancelledStatus, $order->getId()]);
        DB::update('UPDATE SummitTicketType SET QuantitySold = QuantitySold - 1 WHERE ID = ?', [$type->getId()]);
        self::$em->refresh($type);
    }

    public function test_cancel_twice_restores_once()
    {
        $type = $this->createCappedTicketType(10);
        $order_a = $this->createOrderHoldingSlot($type, null);
        $this->createOrderHoldingSlot($type, null);
        $this->assertEquals(2, $type->getQuantitySold());
        $service = $this->buildOrderServiceWithGateway($this->mockGateway());

        $service->cancel(self::$summit, $order_a->getHash());
        $service->cancel(self::$summit, $order_a->getHash());

        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()), 'A second cancel of the same order must not release a second slot');
    }

    public function test_cancel_on_paid_order_throws_and_keeps_quantity_sold()
    {
        $type = $this->createCappedTicketType(10);
        $paid_order = $this->createOrderHoldingSlot($type, 'pi_paid_' . uniqid());
        $paid_order->setPaid();
        self::$em->flush();
        $this->createOrderHoldingSlot($type, null);
        $service = $this->buildOrderServiceWithGateway($this->mockGateway());

        try {
            $service->cancel(self::$summit, $paid_order->getHash());
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->addToAssertionCount(1);
        }

        $this->assertEquals(2, $this->quantitySoldFromDb($type->getId()), 'Cancelling a paid order must not release its slot');
        $this->assertEquals(IOrderConstants::PaidStatus, $this->orderFromDb($paid_order->getId())->getStatus());
    }

    public function test_cancel_abandonable_intent_abandons_then_restores()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_abandon_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $abandoned = false;
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('getCartStatus')->with($cart_id)->andReturn('requires_payment_method');
        $gateway->shouldReceive('abandonCart')->with($cart_id)->andReturnUsing(function () use (&$abandoned) {
            $abandoned = true;
        });
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->cancel(self::$summit, $order->getHash());

        $this->assertTrue($abandoned, 'cancel() must cancel the PaymentIntent before releasing the slot');
        $this->assertEquals(0, $this->quantitySoldFromDb($type->getId()));
        $this->assertEquals(IOrderConstants::CancelledStatus, $this->orderFromDb($order->getId())->getStatus());
    }

    /**
     * Anti-regression (passes before the fix): a PaymentIntent that is already
     * canceled still holds the slot on our side, so cancel() releases it without
     * trying to abandon the intent again.
     */
    public function test_cancel_canceled_intent_restores_without_abandon()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_canceled_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('getCartStatus')->with($cart_id)->andReturn('canceled');
        $gateway->shouldReceive('abandonCart')->never();
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->cancel(self::$summit, $order->getHash());

        $this->assertEquals(0, $this->quantitySoldFromDb($type->getId()));
        $this->assertEquals(IOrderConstants::CancelledStatus, $this->orderFromDb($order->getId())->getStatus());
    }

    public function test_cancel_processing_intent_leaves_order_unchanged()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_processing_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('getCartStatus')->with($cart_id)->andReturn('processing');
        $gateway->shouldReceive('abandonCart')->never();
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->cancel(self::$summit, $order->getHash());

        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()), 'A payment in flight must keep its slot');
        $this->assertEquals(IOrderConstants::ReservedStatus, $this->orderFromDb($order->getId())->getStatus());
    }

    public function test_cancel_unreadable_status_leaves_order_unchanged()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_unreadable_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('getCartStatus')->with($cart_id)->andReturnNull();
        $gateway->shouldReceive('abandonCart')->never();
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->cancel(self::$summit, $order->getHash());

        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()), 'An unreadable gateway status must never release a slot');
        $this->assertEquals(IOrderConstants::ReservedStatus, $this->orderFromDb($order->getId())->getStatus());
    }

    public function test_cancel_abandon_failure_leaves_order_unchanged()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_abandon_fail_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('getCartStatus')->with($cart_id)->andReturn('requires_payment_method');
        $gateway->shouldReceive('abandonCart')->with($cart_id)->andThrow(new \RuntimeException('gateway unavailable'));
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->cancel(self::$summit, $order->getHash());

        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()), 'A failed abandon must not release the slot');
        $this->assertEquals(IOrderConstants::ReservedStatus, $this->orderFromDb($order->getId())->getStatus());
    }

    public function test_cancel_abandon_already_paid_marks_order_paid_without_restore()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_race_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $gateway = $this->mockGateway();
        // the intent was paid between the status read and the cancel attempt
        $gateway->shouldReceive('getCartStatus')->with($cart_id)->andReturn('requires_payment_method', 'succeeded');
        $gateway->shouldReceive('abandonCart')->with($cart_id)->andThrow(new CartAlreadyPaidException('already paid'));
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->cancel(self::$summit, $order->getHash());

        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()), 'A paid intent keeps its slot');
        $this->assertEquals(IOrderConstants::PaidStatus, $this->orderFromDb($order->getId())->getStatus());
    }

    public function test_cancel_without_gateway_configured_throws_and_keeps_quantity_sold()
    {
        $type = $this->createCappedTicketType(10);
        $order = $this->createOrderHoldingSlot($type, 'pi_no_gateway_' . uniqid());
        $service = $this->buildOrderServiceWithGateway(null);

        try {
            $service->cancel(self::$summit, $order->getHash());
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->addToAssertionCount(1);
        }

        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()));
        $this->assertEquals(IOrderConstants::ReservedStatus, $this->orderFromDb($order->getId())->getStatus());
    }

    public function test_payment_failed_on_cancelled_order_keeps_cancelled()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_failed_late_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $order->setCancelled();
        $type->restore(1);
        self::$em->flush();
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('isSuccessFullPayment')->andReturn(false);
        $gateway->shouldReceive('getPaymentError')->andReturn('Your card was declined.');
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->processPayment(['cart_id' => $cart_id], self::$summit);

        $db_order = $this->orderFromDb($order->getId());
        $this->assertEquals(IOrderConstants::CancelledStatus, $db_order->getStatus(), 'A late payment_failed must not move a cancelled order back to Error');
        $this->assertEquals('Your card was declined.', $db_order->getLastError());
    }

    /**
     * Anti-regression (passes before the fix): Error is the only route by which a
     * failed order reaches the revoke cron, so Confirmed -> Error must stay open.
     */
    public function test_payment_failed_on_confirmed_order_moves_to_error()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_failed_confirmed_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $order->setConfirmed();
        self::$em->flush();
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('isSuccessFullPayment')->andReturn(false);
        $gateway->shouldReceive('getPaymentError')->andReturn('Your card was declined.');
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->processPayment(['cart_id' => $cart_id], self::$summit);

        $this->assertEquals(IOrderConstants::ErrorStatus, $this->orderFromDb($order->getId())->getStatus());
        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()), 'An Error order still holds its slot until the cron releases it');
    }

    public function test_succeeded_on_cancelled_order_keeps_cancelled_and_logs_error()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_succeeded_late_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $order->setCancelled();
        $type->restore(1);
        self::$em->flush();
        $this->createOrderHoldingSlot($type, null);
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('isSuccessFullPayment')->andReturn(true);
        $service = $this->buildOrderServiceWithGateway($gateway);
        Log::spy();

        $service->processPayment(['cart_id' => $cart_id], self::$summit);

        $this->assertEquals(IOrderConstants::CancelledStatus, $this->orderFromDb($order->getId())->getStatus(), 'A cancelled order must never be revived by a late succeeded webhook');
        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()));
        Log::shouldHaveReceived('error')->withArgs(function ($message) use ($order, $cart_id) {
            return is_string($message)
                && str_contains($message, (string)$order->getId())
                && str_contains($message, $cart_id);
        })->once();
    }

    public function test_revoke_after_widget_cancel_does_not_restore()
    {
        $type = $this->createCappedTicketType(10);
        $order_a = $this->createOrderHoldingSlot($type, 'pi_revoke_a_' . uniqid());
        $this->createOrderHoldingSlot($type, 'pi_revoke_b_' . uniqid());
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('getCartStatus')->andReturn('requires_payment_method');
        $gateway->shouldReceive('abandonCart')->andReturnNull();
        $service = $this->buildOrderServiceWithGateway($gateway);

        // the widget cancels A after the cron listed it but before its turn in the loop
        $this->cancelOrderFromAnotherProcess($order_a, $type);
        $service->processOrder2Revoke($order_a->getId());

        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()), 'The cron must not release a slot the widget already released');
    }

    public function test_revoke_error_order_with_canceled_intent_moves_to_cancelled()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_zombie_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $this->createOrderHoldingSlot($type, null);
        // the incident shape: tickets Cancelled and slot released, order flipped back to Error
        $order->setCancelled();
        $type->restore(1);
        self::$em->flush();
        DB::update('UPDATE SummitOrder SET Status = ? WHERE ID = ?', [IOrderConstants::ErrorStatus, $order->getId()]);
        self::$em->refresh($order);
        $this->assertEquals(IOrderConstants::ErrorStatus, $order->getStatus());
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('getCartStatus')->with($cart_id)->andReturn('canceled');
        $gateway->shouldReceive('abandonCart')->never();
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->processOrder2Revoke($order->getId());

        $this->assertEquals(IOrderConstants::CancelledStatus, $this->orderFromDb($order->getId())->getStatus(), 'An Error order whose intent is canceled must end Cancelled, not stay Error forever');
        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()), 'Tickets already Cancelled must not be released again');
    }

    public function test_revoke_unreadable_status_skips_order()
    {
        $type = $this->createCappedTicketType(10);
        $cart_id = 'pi_revoke_null_' . uniqid();
        $order = $this->createOrderHoldingSlot($type, $cart_id);
        $gateway = $this->mockGateway();
        $gateway->shouldReceive('getCartStatus')->with($cart_id)->andReturnNull();
        $gateway->shouldReceive('abandonCart')->never();
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->processOrder2Revoke($order->getId());

        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()), 'The cron must not release a slot while the PaymentIntent is still chargeable');
        $this->assertEquals(IOrderConstants::ReservedStatus, $this->orderFromDb($order->getId())->getStatus());
    }

    /**
     * Guard for the refresh fix (passes before it): an order deleted between the
     * cron listing and its turn must be skipped, not crash the whole run.
     */
    public function test_revoke_deleted_order_returns_silently()
    {
        $type = $this->createCappedTicketType(10);
        $order = $this->createOrderHoldingSlot($type, null);
        $order_id = $order->getId();
        self::$summit->removeOrder($order);
        self::$em->flush();
        $service = $this->buildOrderServiceWithGateway($this->mockGateway());

        $service->processOrder2Revoke($order_id);

        self::$em->clear();
        $this->assertNull(self::$em->find(SummitOrder::class, $order_id));
    }

    public function test_confirm_cron_after_widget_cancel_does_not_restore()
    {
        $type = $this->createCappedTicketType(10);
        $cart_b = 'pi_confirm_b_' . uniqid();
        $cart_a = 'pi_confirm_a_' . uniqid();
        $order_b = $this->createOrderHoldingSlot($type, $cart_b);
        $order_a = $this->createOrderHoldingSlot($type, $cart_a);
        $order_b->setConfirmed();
        $order_a->setConfirmed();
        self::$em->flush();
        $this->assertEquals(2, $type->getQuantitySold());
        $gateway = $this->mockGateway();
        $processed_order_id = null;
        // getAllConfirmedOlderThanXMinutes has no ORDER BY, so the cron may visit A or B first.
        // While the cron processes the first listed order, the widget cancels the other one,
        // which is already listed but still stale in memory.
        $gateway->shouldReceive('getCartStatus')->andReturnUsing(function ($cart_id) use (
            $cart_b,
            $order_a,
            $order_b,
            $type,
            &$processed_order_id
        ) {
            if ($cart_id === $cart_b) {
                $processed_order_id = $order_b->getId();
                $this->cancelOrderFromAnotherProcess($order_a, $type);
            } else {
                $processed_order_id = $order_a->getId();
                $this->cancelOrderFromAnotherProcess($order_b, $type);
            }
            return 'processing';
        });
        $service = $this->buildOrderServiceWithGateway($gateway);

        $service->confirmOrdersOlderThanNMinutes(0);

        $this->assertNotNull($processed_order_id, 'The cron must have queried the gateway for one of the two orders');
        $this->assertEquals(1, $this->quantitySoldFromDb($type->getId()), 'The confirm cron must not release a slot the widget already released');
        $this->assertEquals(IOrderConstants::ConfirmedStatus, $this->orderFromDb($processed_order_id)->getStatus());
    }
}
