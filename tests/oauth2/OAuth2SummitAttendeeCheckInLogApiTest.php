<?php namespace Tests;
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
use App\Models\Foundation\Main\IGroup;
use models\main\IMemberRepository;
use models\main\Member;
use models\summit\ISummitRepository;
use models\summit\Summit;
use Illuminate\Support\Facades\App;
use models\summit\SummitAccessLevelType;
use models\summit\SummitAttendee;
use models\summit\SummitAttendeeCheckInLog;
use App\Services\Model\ISummitOrderService;
use libs\utils\ITransactionService;
use models\summit\SummitAttendeeBadge;

/**
 * Check in / check out audit log (ADR-005): writers on the 3 call sites + read API.
 * Class OAuth2SummitAttendeeCheckInLogApiTest
 * @package Tests
 */
class OAuth2SummitAttendeeCheckInLogApiTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    protected function setUp(): void
    {
        $this->current_group = IGroup::TrackChairs;
        parent::setUp();
        self::$defaultMember = self::$member;
        self::insertSummitTestData();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    private function getAttendee(): SummitAttendee
    {
        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);
        return $attendee;
    }

    // HTTP requests reset the EntityManager, so self::$summit goes stale between calls
    private function freshSummit(): Summit
    {
        return App::make(ISummitRepository::class)->getById(self::$summit->getId());
    }

    private function freshMember(): Member
    {
        return App::make(IMemberRepository::class)->getById(self::$defaultMember->getId());
    }

    private function setCheckedIn(SummitAttendee $attendee, bool $value): void
    {
        $attendee->setSummitHallCheckedIn($value);
        self::$em->persist($attendee);
        self::$em->flush();
    }

    private function makeBadgePrintable(SummitAttendeeBadge $badge): void
    {
        $in_person = new SummitAccessLevelType();
        $in_person->setName(SummitAccessLevelType::IN_PERSON);
        self::$summit->addBadgeAccessLevelType($in_person);
        $badge->getType()->addAccessLevel($in_person);
        $badge->getType()->addAllowedViewType(self::$default_badge_view_type);
        self::$em->flush();
    }

    private function updateAttendee(SummitAttendee $attendee, array $extra)
    {
        $params = [
            'id' => self::$summit->getId(),
            'attendee_id' => $attendee->getId(),
        ];

        $data = array_merge([
            'first_name' => $attendee->getFirstName(),
            'surname' => $attendee->getSurname(),
            'email' => $attendee->getEmail(),
        ], $extra);

        return $this->action(
            "PUT",
            "OAuth2SummitAttendeesApiController@updateAttendee",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );
    }

    private function getLogs(int $attendee_id, array $extra = [])
    {
        $params = array_merge([
            'id' => self::$summit->getId(),
            'attendee_id' => $attendee_id,
            'page' => 1,
            'per_page' => 50,
            'order' => '+id',
        ], $extra);

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeeCheckInLogApiController@getAllByAttendee",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders()
        );

        $this->assertResponseStatus(200);
        $page = json_decode($response->getContent());
        $this->assertNotNull($page);
        return $page;
    }

    public function testAdminCheckInIsLogged(): void
    {
        $attendee = $this->getAttendee();
        $this->setCheckedIn($attendee, false);

        $this->updateAttendee($attendee, ['summit_hall_checked_in' => true]);
        $this->assertResponseStatus(201);

        $page = $this->getLogs($attendee->getId());
        $this->assertEquals(1, $page->total);
        $log = $page->data[0];
        $this->assertEquals(SummitAttendeeCheckInLog::ActionCheckedIn, $log->action);
        $this->assertEquals(SummitAttendeeCheckInLog::SourceAdminUI, $log->source);
        $this->assertEquals($attendee->getId(), $log->attendee_id);
        $this->assertEquals(self::$defaultMember->getId(), $log->actor_id);
        $this->assertTrue(empty($log->reason));
    }

    public function testAdminCheckOutWithoutReasonIsRejected(): void
    {
        $attendee = $this->getAttendee();
        $this->setCheckedIn($attendee, true);

        $this->updateAttendee($attendee, ['summit_hall_checked_in' => false]);
        $this->assertResponseStatus(412);

        $this->updateAttendee($attendee, ['summit_hall_checked_in' => false, 'reason' => '   ']);
        $this->assertResponseStatus(412);

        // "0" is accepted by the boolean rule and must be treated as a check out as well
        $this->updateAttendee($attendee, ['summit_hall_checked_in' => '0']);
        $this->assertResponseStatus(412);

        self::$em->clear();
        $attendee = self::$em->find(SummitAttendee::class, $attendee->getId());
        $this->assertTrue($attendee->hasCheckedIn());
        $this->assertEquals(0, $this->getLogs($attendee->getId())->total);
    }

    public function testAdminCheckOutWithReasonIsLogged(): void
    {
        $attendee = $this->getAttendee();
        $this->setCheckedIn($attendee, true);

        $this->updateAttendee($attendee, [
            'summit_hall_checked_in' => false,
            'reason' => 'Left the venue',
        ]);
        $this->assertResponseStatus(201);

        $page = $this->getLogs($attendee->getId(), ['expand' => 'actor']);
        $this->assertEquals(1, $page->total);
        $log = $page->data[0];
        $this->assertEquals(SummitAttendeeCheckInLog::ActionCheckedOut, $log->action);
        $this->assertEquals(SummitAttendeeCheckInLog::SourceAdminUI, $log->source);
        $this->assertEquals('Left the venue', $log->reason);
        $this->assertEquals(self::$defaultMember->getId(), $log->actor->id);
        $this->assertNotEmpty($log->client_id);

        // boolean/date read model keeps working
        self::$em->clear();
        $attendee = self::$em->find(SummitAttendee::class, $attendee->getId());
        $this->assertFalse($attendee->hasCheckedIn());
        $this->assertNull($attendee->getSummitHallCheckedInDate());
    }

    public function testUpdateWithoutStateChangeDoesNotLog(): void
    {
        $attendee = $this->getAttendee();
        $this->setCheckedIn($attendee, true);

        // same value
        $this->updateAttendee($attendee, ['summit_hall_checked_in' => true]);
        $this->assertResponseStatus(201);
        // field not sent
        $this->updateAttendee($attendee, []);
        $this->assertResponseStatus(201);

        $this->assertEquals(0, $this->getLogs($attendee->getId())->total);
    }

    public function testCreateAttendeeAlreadyCheckedInIsLogged(): void
    {
        $response = $this->action(
            "POST",
            "OAuth2SummitAttendeesApiController@addAttendee",
            ['id' => self::$summit->getId()],
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode([
                'member_id' => self::$member2->getId(),
                'summit_hall_checked_in' => true,
            ])
        );
        $this->assertResponseStatus(201);
        $attendee = json_decode($response->getContent());

        $page = $this->getLogs($attendee->id);
        $this->assertEquals(1, $page->total);
        $this->assertEquals(SummitAttendeeCheckInLog::ActionCheckedIn, $page->data[0]->action);
        $this->assertEquals(SummitAttendeeCheckInLog::SourceAdminUI, $page->data[0]->source);
    }

    public function testCreateAttendeeNotCheckedInIsNotLogged(): void
    {
        $response = $this->action(
            "POST",
            "OAuth2SummitAttendeesApiController@addAttendee",
            ['id' => self::$summit->getId()],
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode(['member_id' => self::$member2->getId()])
        );
        $this->assertResponseStatus(201);
        $attendee = json_decode($response->getContent());

        $this->assertEquals(0, $this->getLogs($attendee->id)->total);
    }

    public function testBadgeScanCheckInIsLogged(): void
    {
        $attendee = $this->getAttendee();
        $this->setCheckedIn($attendee, false);
        $badge = $attendee->getFirstTicket()->getBadge();

        $this->action(
            "PUT",
            "OAuth2SummitBadgeScanApiController@checkIn",
            ['id' => self::$summit->getId()],
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode(['qr_code' => $badge->generateQRCode()])
        );
        $this->assertResponseStatus(201);

        $page = $this->getLogs($attendee->getId());
        $this->assertEquals(1, $page->total);
        $this->assertEquals(SummitAttendeeCheckInLog::ActionCheckedIn, $page->data[0]->action);
        $this->assertEquals(SummitAttendeeCheckInLog::SourceBadgeScan, $page->data[0]->source);

        // already checked in: rejected and nothing else is logged
        $this->action(
            "PUT",
            "OAuth2SummitBadgeScanApiController@checkIn",
            ['id' => self::$summit->getId()],
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode(['qr_code' => $badge->generateQRCode()])
        );
        $this->assertResponseStatus(412);
        $this->assertEquals(1, $this->getLogs($attendee->getId())->total);
    }

    public function testBadgePrintCheckInIsLogged(): void
    {
        $attendee = $this->getAttendee();
        $this->setCheckedIn($attendee, false);
        // the fixture shares one badge instance across several tickets, but only the
        // last one owns it (OneToOne): use the owner, the only ticket whose badge
        // survives an EntityManager reset between calls
        $badge = $attendee->getFirstTicket()->getBadge();
        $ticket = $badge->getTicket();

        $this->makeBadgePrintable($badge);

        $service = App::make(ISummitOrderService::class);

        // check_in = false: printed but not checked in => nothing logged
        $service->printAttendeeBadge(
            $this->freshSummit(), $ticket->getId(), self::$default_badge_view_type->getName(), $this->freshMember(), ['check_in' => false]
        );
        $this->assertEquals(0, $this->getLogs($attendee->getId())->total);

        // default: checks in on print
        $service->printAttendeeBadge(
            $this->freshSummit(), $ticket->getId(), self::$default_badge_view_type->getName(), $this->freshMember()
        );
        $page = $this->getLogs($attendee->getId());
        $this->assertEquals(1, $page->total);
        $this->assertEquals(SummitAttendeeCheckInLog::SourceBadgePrint, $page->data[0]->source);
        $this->assertEquals(self::$defaultMember->getId(), $page->data[0]->actor_id);

        // already checked in: printing again does not log again
        $service->printAttendeeBadge(
            $this->freshSummit(), $ticket->getId(), self::$default_badge_view_type->getName(), $this->freshMember()
        );
        $this->assertEquals(1, $this->getLogs($attendee->getId())->total);
    }

    public function testFilterByAction(): void
    {
        $attendee = $this->getAttendee();
        $this->setCheckedIn($attendee, false);

        $this->updateAttendee($attendee, ['summit_hall_checked_in' => true]);
        $this->updateAttendee($attendee, ['summit_hall_checked_in' => false, 'reason' => 'test']);

        $this->assertEquals(2, $this->getLogs($attendee->getId())->total);

        $page = $this->getLogs($attendee->getId(), ['filter' => 'action==CHECKED_OUT']);
        $this->assertEquals(1, $page->total);
        $this->assertEquals('test', $page->data[0]->reason);

        $page = $this->getLogs($attendee->getId(), ['filter' => 'source==BADGE_SCAN']);
        $this->assertEquals(0, $page->total);
    }

    public function testExportCSV(): void
    {
        $attendee = $this->getAttendee();
        $this->setCheckedIn($attendee, false);
        $this->updateAttendee($attendee, ['summit_hall_checked_in' => true]);

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeeCheckInLogApiController@getAllByAttendeeCSV",
            ['id' => self::$summit->getId(), 'attendee_id' => $attendee->getId()],
            [],
            [],
            [],
            $this->getAuthHeaders()
        );

        $this->assertResponseStatus(200);
        $content = $response->getContent();
        $this->assertStringContainsString('action', $content);
        $this->assertStringContainsString('CHECKED_IN', $content);
        $this->assertStringContainsString('ADMIN_UI', $content);
    }

    public function testUnknownAttendeeReturns404(): void
    {
        $this->action(
            "GET",
            "OAuth2SummitAttendeeCheckInLogApiController@getAllByAttendee",
            ['id' => self::$summit->getId(), 'attendee_id' => 99999999],
            [],
            [],
            [],
            $this->getAuthHeaders()
        );
        $this->assertResponseStatus(404);
    }

    public function testAttendeeOfAnotherSummitReturns404(): void
    {
        $attendee = $this->getAttendee();

        foreach (['getAllByAttendee', 'getAllByAttendeeCSV'] as $method) {
            $this->action(
                "GET",
                "OAuth2SummitAttendeeCheckInLogApiController@" . $method,
                ['id' => self::$summit2->getId(), 'attendee_id' => $attendee->getId()],
                [],
                [],
                [],
                $this->getAuthHeaders()
            );
            $this->assertResponseStatus(404);
        }
    }

    public function testOrderingAndPagination(): void
    {
        $attendee = $this->getAttendee();
        $this->setCheckedIn($attendee, false);

        // 3 check ins and 3 check outs, alternated
        for ($i = 1; $i <= 3; $i++) {
            $this->updateAttendee($attendee, ['summit_hall_checked_in' => true]);
            $this->assertResponseStatus(201);
            $this->updateAttendee($attendee, ['summit_hall_checked_in' => false, 'reason' => 'check out ' . $i]);
            $this->assertResponseStatus(201);
        }

        $in = SummitAttendeeCheckInLog::ActionCheckedIn;
        $out = SummitAttendeeCheckInLog::ActionCheckedOut;

        $asc = $this->getLogs($attendee->getId(), ['order' => '+id']);
        $this->assertEquals(6, $asc->total);
        $this->assertEquals([$in, $out, $in, $out, $in, $out], array_column($asc->data, 'action'));
        $ids = array_column($asc->data, 'id');
        $sorted = $ids;
        sort($sorted);
        $this->assertEquals($sorted, $ids);

        $desc = $this->getLogs($attendee->getId(), ['order' => '-id']);
        $this->assertEquals(array_reverse($ids), array_column($desc->data, 'id'));

        $first = $this->getLogs($attendee->getId(), ['order' => '+id', 'page' => 1, 'per_page' => 5]);
        $this->assertEquals(6, $first->total);
        $this->assertEquals(5, $first->per_page);
        $this->assertEquals(1, $first->current_page);
        $this->assertEquals(2, $first->last_page);
        $this->assertEquals(array_slice($ids, 0, 5), array_column($first->data, 'id'));

        $second = $this->getLogs($attendee->getId(), ['order' => '+id', 'page' => 2, 'per_page' => 5]);
        $this->assertEquals(2, $second->current_page);
        $this->assertEquals(array_slice($ids, 5), array_column($second->data, 'id'));
        $this->assertEquals('check out 3', $second->data[0]->reason);
    }

    public function testLogRollsBackWithTheTransaction(): void
    {
        $attendee = $this->getAttendee();
        $this->setCheckedIn($attendee, false);
        $badge = $attendee->getFirstTicket()->getBadge();
        $ticket = $badge->getTicket();
        $this->makeBadgePrintable($badge);

        $service = App::make(ISummitOrderService::class);
        $tx_service = App::make(ITransactionService::class);

        try {
            $tx_service->transaction(function () use ($service, $ticket) {
                // checks in and logs inside the caller's transaction ...
                $badge = $service->printAttendeeBadge(
                    $this->freshSummit(), $ticket->getId(), self::$default_badge_view_type->getName(), $this->freshMember()
                );
                $this->assertTrue($badge->getTicket()->getOwner()->hasCheckedIn());
                // ... which then fails
                throw new \RuntimeException('forced rollback');
            });
            $this->fail('the transaction should have failed');
        } catch (\RuntimeException $ex) {
            $this->assertEquals('forced rollback', $ex->getMessage());
        }

        // neither the log record nor the check in survive
        $this->assertEquals(0, $this->getLogs($attendee->getId())->total);
        $attendee = $this->freshSummit()->getAttendeeById($attendee->getId());
        $this->assertNotNull($attendee);
        $this->assertFalse($attendee->hasCheckedIn());
    }
}
