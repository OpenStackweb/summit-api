<?php namespace Tests;
/**
 * Copyright 2017 OpenStack Foundation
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
use App\Jobs\Emails\SummitAttendeeTicketRegenerateHashEmail;
use App\Models\Foundation\Main\IGroup;
use App\Models\ResourceServer\IAccessTokenService;
use Illuminate\Support\Facades\App;
use LaravelDoctrine\ORM\Facades\EntityManager;
use models\summit\SummitAttendee;
use models\summit\SummitAttendeeBadge;
/**
 * Class OAuth2AttendeesApiTest
 * @package Tests
 */
class OAuth2AttendeesApiTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;


    protected function setUp():void
    {
        $this->current_group = IGroup::TrackChairs;
        parent::setUp();
        self::$defaultMember = self::$member;
        self::insertSummitTestData();
    }

    protected function tearDown():void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    public function testGetAttendees(){

        $params = [

            'id'       => self::$summit->getId(),
            'page'     => 1,
            'per_page' => 10,
            'order'    => '+tickets_count',
            'filter'   => 'tags==tools',
            'expand'   => 'member,schedule,rsvp,tickets,tags,tickets.ticket_type'
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAttendeesBySummit",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $attendees = json_decode($content);
        $this->assertTrue(!is_null($attendees));
    }

    public function testGetAttendeesCSV(){

        $params = [

            'id'       => self::$summit->getId(),
            'page'     => 1,
            'per_page' => 10
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAttendeesBySummitCSV",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $this->assertTrue(!is_null($content));
    }

    public function testGetOwnAttendee(){

        $params = [
            'id' => self::$summit->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getOwnAttendee",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $attendee = json_decode($content);
        $this->assertTrue(!is_null($attendee));
    }

    public function testGetOwnAttendeeGeneratesBadgeQRCodeOnFirstRead(){

        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);
        $ticket = $attendee->getTickets()->first();
        $this->assertNotNull($ticket);
        $badge = $ticket->getBadge();
        $this->assertNotNull($badge);
        $badge_id = $badge->getId();

        // simulate a never-printed badge (qr_code null) by nulling the private field directly
        $prop = new \ReflectionProperty(SummitAttendeeBadge::class, 'qr_code');
        $prop->setAccessible(true);
        $prop->setValue($badge, null);
        EntityManager::flush();
        EntityManager::clear();

        $params = [
            'id'     => self::$summit->getId(),
            'expand' => 'tickets,tickets.badge',
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getOwnAttendee",
            $params,
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(200);
        $content = json_decode($response->getContent());
        $this->assertTrue(!is_null($content));
        $this->assertNotEmpty($content->tickets);

        $ticket_with_badge = null;
        foreach ($content->tickets as $t) {
            if (isset($t->badge) && $t->badge->id === $badge_id) {
                $ticket_with_badge = $t;
                break;
            }
        }
        $this->assertNotNull($ticket_with_badge, "response did not include the ticket's badge");
        $this->assertNotEmpty($ticket_with_badge->badge->qr_code);
        $first_qr_code = $ticket_with_badge->badge->qr_code;

        // persisted, not just computed in-response
        EntityManager::clear();
        $reloaded_badge = EntityManager::getRepository(SummitAttendeeBadge::class)->find($badge_id);
        $this->assertNotEmpty($reloaded_badge->getQRCode());

        // second read is idempotent (identical value, not recomputed)
        $response2 = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getOwnAttendee",
            $params,
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(200);
        $content2 = json_decode($response2->getContent());
        $ticket_with_badge2 = null;
        foreach ($content2->tickets as $t) {
            if (isset($t->badge) && $t->badge->id === $badge_id) {
                $ticket_with_badge2 = $t;
                break;
            }
        }
        $this->assertNotNull($ticket_with_badge2);
        $this->assertEquals($first_qr_code, $ticket_with_badge2->badge->qr_code);
    }

    public function testGetOwnAttendeeDoesNotGenerateBadgeQRCodeWhenBadgeNotExpanded(){

        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);
        $ticket = $attendee->getTickets()->first();
        $this->assertNotNull($ticket);
        $badge = $ticket->getBadge();
        $this->assertNotNull($badge);
        $badge_id = $badge->getId();

        // simulate a never-printed badge (qr_code null) by nulling the private field directly
        $prop = new \ReflectionProperty(SummitAttendeeBadge::class, 'qr_code');
        $prop->setAccessible(true);
        $prop->setValue($badge, null);
        EntityManager::flush();
        EntityManager::clear();

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        // no 'expand' param at all - badge relation not requested
        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getOwnAttendee",
            ['id' => self::$summit->getId()],
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(200);

        $badge_after = EntityManager::getRepository(SummitAttendeeBadge::class)->find($badge_id);
        $this->assertEmpty($badge_after->getQRCode(), "badge QR was generated even though tickets.badge was not expanded");

        // expand=tickets only (no .badge sub-expand) - still must not trigger generation
        $response2 = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getOwnAttendee",
            ['id' => self::$summit->getId(), 'expand' => 'tickets'],
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(200);

        EntityManager::clear();
        $badge_after2 = EntityManager::getRepository(SummitAttendeeBadge::class)->find($badge_id);
        $this->assertEmpty($badge_after2->getQRCode(), "badge QR was generated for expand=tickets without .badge");
    }

    public function testGetAttendeeByID(){

        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);

        $params = [
            'id'          => self::$summit->getId(),
            'attendee_id' => $attendee->getId(),
            'expand'      => 'member,schedule,tickets,groups,rsvp,all_affiliations,summit'
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAttendee",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $attendee = json_decode($content);
        $this->assertTrue(!is_null($attendee));

        $this->assertObjectHasProperty('member', $attendee);
        $this->assertEquals(self::$defaultMember->getId(), $attendee->member->id);
        $this->assertObjectNotHasProperty('member_id', $attendee);

        $this->assertObjectHasProperty('summit', $attendee);
        $this->assertEquals(self::$summit->getId(), $attendee->summit->id);
        $this->assertObjectNotHasProperty('summit_id', $attendee);

        $this->assertIsArray($attendee->tickets);
        $this->assertNotEmpty($attendee->tickets);
        foreach ($attendee->tickets as $ticket) {
            $this->assertObjectHasProperty('id', $ticket);
        }

        return $attendee;
    }

    public function testGetAttendeeByIDExpandSummitWithNestedFields(){

        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);

        $params = [
            'id'          => self::$summit->getId(),
            'attendee_id' => $attendee->getId(),
            'expand'      => 'summit',
            'fields'      => 'email,summit.name',
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAttendee",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $attendee = json_decode($content);
        $this->assertTrue(!is_null($attendee));

        // top-level `fields` narrows the attendee's own array_mappings attributes ...
        $this->assertObjectHasProperty('email', $attendee);
        $this->assertObjectNotHasProperty('first_name', $attendee);

        // ... while the dotted `summit.name` entry narrows the nested expanded summit object,
        // via AbstractSerializer::filterFieldsByPrefix() stripping the "summit." prefix before
        // it reaches SummitSerializer::serialize() - so the nested object is filtered down to
        // JUST 'name' (SilverStripeSerializer's own 'id' array_mapping is fields-gated exactly
        // like every other attribute, so it does NOT get a free pass here).
        $this->assertObjectHasProperty('summit', $attendee);
        $this->assertObjectNotHasProperty('summit_id', $attendee);
        $this->assertEquals(self::$summit->getName(), $attendee->summit->name);
        $this->assertObjectNotHasProperty('id', $attendee->summit);
        $this->assertObjectNotHasProperty('start_date', $attendee->summit);
    }

    public function testGetAttendeeByIDNotesRelationFallbackAndExpand(){

        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);
        $this->assertNotEmpty($attendee->getNotes());

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        // relations=notes without expand=notes -> SummitAttendeeAdminSerializer::serialize()'s
        // id-list fallback (mirrors OpenStackReleaseSerializer::serialize()'s `components`
        // pattern: "if it's in relations and not expanded, send the ids").
        $params = [
            'id'          => self::$summit->getId(),
            'attendee_id' => $attendee->getId(),
            'relations'   => 'notes',
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAttendee",
            $params,
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(200);
        $content = json_decode($response->getContent());
        $this->assertTrue(!is_null($content));
        $this->assertObjectHasProperty('notes', $content);
        $this->assertIsArray($content->notes);
        $this->assertNotEmpty($content->notes);
        foreach ($content->notes as $note_id) {
            $this->assertIsInt($note_id);
        }

        // expand=notes -> full note objects, overriding the id-list fallback above.
        $params['expand'] = 'notes';

        $response2 = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAttendee",
            $params,
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(200);
        $content2 = json_decode($response2->getContent());
        $this->assertTrue(!is_null($content2));
        $this->assertObjectHasProperty('notes', $content2);
        $this->assertIsArray($content2->notes);
        $this->assertNotEmpty($content2->notes);
        foreach ($content2->notes as $note) {
            $this->assertObjectHasProperty('id', $note);
        }
    }

    public function testGetAttendeeByOrderID(){

        $params = [

            'id'       => self::$summit->getId(),
            'page'     => 1,
            'per_page' => 10,
            'order'    => '+external_order_id',
            'filter'   => 'external_order_id==615528547',
            'expand'   => 'member,schedule,tickets,ticket_type,all_affiliations'
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAttendeesBySummit",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $attendees = json_decode($content);
        $this->assertTrue(!is_null($attendees));
    }

    public function testAddAttendee(){
        $params = [
            'id' => self::$summit->getId(),
        ];

        $data = [
            'member_id' => self::$member2->getId(),
            'tags' => ['tag#1', 'tag#2']
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitAttendeesApiController@addAttendee",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $attendee = json_decode($content);
        $this->assertTrue(!is_null($attendee));
        return $attendee;
    }

    public function testDeleteAttendee(){
        $attendee = $this->testAddAttendee(3);

        $params = [
            'id' => self::$summit->getId(),
            'attendee_id' => $attendee->id
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "DELETE",
            "OAuth2SummitAttendeesApiController@deleteAttendee",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(204);
    }

    public function testUpdateAttendee(){
        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);

        $params = [
            'id' => self::$summit->getId(),
            'attendee_id' => $attendee->getId()
        ];

        $data = [
            'share_contact_info' => true,
            'first_name' => 'Sebastian',
            'surname' => 'Marcet',
            'email' => 'smarcet@gmail.com',
            'extra_questions' => [
                ['question_id' => 3, 'answer' => 'XL'],
                ['question_id' => 4, 'answer' => 'None'],
                ['question_id' => 5, 'answer' => 'None'],
            ],
            'tags' => ['tag#2','tag#3', 'tag#4']
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2SummitAttendeesApiController@updateAttendee",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $attendee = json_decode($content);
        $this->assertTrue(!is_null($attendee));
        return $attendee;
    }

    public function testUpdateAttendeeNotesUnicode(){
        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);

        $admin_notes = '嘗試特殊字符';

        $params = [
            'id' => self::$summit->getId(),
            'attendee_id' => $attendee->getId(),
            'expand'   => 'admin_notes'
        ];

        $data = [
            'first_name' => 'Clint',
            'surname' => 'Espinoza',
            'email' => 'clint@gmail.com',
            'admin_notes' => $admin_notes,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2SummitAttendeesApiController@updateAttendee",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $attendee = json_decode($content);
        $this->assertTrue(!is_null($attendee));
        return $attendee;
    }

    public function testAddAttendeeTicket(){
        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);

        $params = [
            'id'          => self::$summit->getId(),
            'attendee_id' => $attendee->getId(),
        ];

        $data = [
            'ticket_type_id'       => self::$default_ticket_type->getId(),
            'external_order_id'    => '617372932',
            'external_attendee_id' => '774078887',
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitAttendeesApiController@addAttendeeTicket",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $ticket = json_decode($content);
        $this->assertTrue(!is_null($ticket));
        return $ticket;
    }

    public function testAddAttendeeTicketFailsOnInvalidPromoCode(){
        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);
        $attendee_id = $attendee->getId();
        $initial_ticket_count = $attendee->getTickets()->count();

        $params = [
            'id'          => self::$summit->getId(),
            'attendee_id' => $attendee_id,
        ];

        $data = [
            'ticket_type_id' => self::$default_ticket_type->getId(),
            'promo_code'     => 'DOES-NOT-EXIST-' . uniqid(),
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitAttendeesApiController@addAttendeeTicket",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(404);
        $decoded = json_decode($content);
        $this->assertNotNull($decoded);
        $this->assertStringContainsString('Promo code', $decoded->message);

        self::$em->clear();
        $reFetched = App::make(\models\summit\ISummitAttendeeRepository::class)->getById($attendee_id);
        $this->assertNotNull($reFetched);
        $this->assertEquals($initial_ticket_count, $reFetched->getTickets()->count());
    }

    public function testDeleteAttendeeTicket(){
        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $params = [
            'id'          => self::$summit->getId(),
            'attendee_id' => $attendee->getId(),
            'ticket_id'   => $attendee->getTickets()->first()->getId()
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "DELETE",
            "OAuth2SummitAttendeesApiController@deleteAttendeeTicket",
            $params,
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(204);
    }

    public function testReassignAttendeeTicket(){
        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);
        $params = [
            'id'          => self::$summit->getId(),
            'attendee_id' => $attendee->getId(),
            'ticket_id'   => $attendee->getTickets()->first()->getId(),
        ];

        $data = [
            'attendee_email' => self::$member2->getEmail(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2SummitAttendeesApiController@reassignAttendeeTicket",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $ticket = json_decode($content);
        $this->assertTrue(!is_null($ticket));
        return $ticket;
    }

    public function testSendAttendeesBulkEmail() {

        $params = [
            'id' => self::$summit->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $data = [
            'email_flow_event'  => SummitAttendeeTicketRegenerateHashEmail::EVENT_SLUG,
            'attendees_ids'     => [ 6039 ],
            'test_email_recipient'    => 'test_recip@nomail.com',
            'outcome_email_recipient' => 'outcome_recip@nomail.com',
        ];

        $response = $this->action
        (
            "PUT",
            "OAuth2SummitAttendeesApiController@send",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
    }

    public function testCurrentSummitMyAttendeeFail404()
    {
        App::singleton('App\Models\ResourceServer\IAccessTokenService', AccessTokenServiceStub2::class);

        $params = [
            'expand'       => 'schedule',
            'id'           =>  self::$summit->getAttendees()[0]->getId(),
            'attendee_id'  => 'me',
            'access_token' => $this->access_token
        ];

        $headers  = array("HTTP_Authorization" => " Bearer " . $this->access_token);
        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAttendee",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(404);
    }

    public function testCurrentSummitMyAttendeeOK()
    {
        $params = [

            'expand' => 'schedule,ticket_type,speaker,feedback',
            'id' => self::$summit->getId(),
            'attendee_id' => self::$summit->getAttendees()[0]->getId()
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAttendee",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders()
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $attendee = json_decode($content);
        $this->assertTrue(!is_null($attendee));
    }

    public function testCurrentSummitMyAttendeeSchedule()
    {
        $params = [
            'id' => self::$summit->getId(),
            'attendee_id' => 'me'
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAttendeeSchedule",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders()
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $attendee = json_decode($content);
        $this->assertTrue(!is_null($attendee));
    }

    public function testCurrentSummitMyAttendeeAddToSchedule()
    {
        $params = [
            'id'          => self::$summit->getId(),
            'attendee_id' => 'me',
            'event_id'    => self::$presentations[0]->getId()
        ];

        $this->action(
            "POST",
            "OAuth2SummitAttendeesApiController@addEventToAttendeeSchedule",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders()
        );
        $this->assertResponseStatus(201);
    }

    public function testCurrentSummitMyAttendeeScheduleUnset()
    {

        $params = [
            'id'          => self::$summit->getId(),
            'attendee_id' => 'me',
            'event_id'    => self::$presentations[0]->getId()
        ];

        $this->action(
            "POST",
            "OAuth2SummitAttendeesApiController@addEventToAttendeeSchedule",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders()
        );
        $this->assertResponseStatus(201);

        $params = [

            'id'          => self::$summit->getId(),
            'attendee_id' => 'me',
            'event_id'    => self::$presentations[0]->getId()
        ];

        $this->action(
            "DELETE",
            "OAuth2SummitAttendeesApiController@removeEventFromAttendeeSchedule",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders()
        );
        $this->assertResponseStatus(204);
    }


    // GET /api/v1/summits/all/attendees

    private function addMemberAttendeeOnSummit2(): SummitAttendee
    {
        $attendee = new SummitAttendee();
        $attendee->setMember(self::$member);
        // not the member's email: found by email only through its member
        $attendee->setEmail('another.address@test.com');
        $attendee->setFirstName(self::$member->getFirstName());
        $attendee->setSurname(self::$member->getLastName());
        self::$summit2->addAttendee($attendee);
        self::$em->persist(self::$summit2);
        self::$em->flush();
        return $attendee;
    }

    private function actAsMemberOf(string $group): void
    {
        self::setMemberDefaultGroup($group);
        // the default stub reports the administrators IdP group, which would make isAdmin() true
        self::$service = new AccessTokenServiceStub([['slug' => $group]]);
        App::singleton(IAccessTokenService::class, function () { return self::$service; });
        self::$service->setUserId(self::$member->getUserExternalId());
        self::$service->setUserExternalId(self::$member->getUserExternalId());
        self::$service->setUserEmail(self::$member->getEmail());
        self::$service->setUserFirstName(self::$member->getFirstName());
        self::$service->setUserLastName(self::$member->getLastName());
    }

    private function getAllSummitsAttendees(array $params)
    {
        $response = $this->action(
            "GET",
            "OAuth2SummitAttendeesApiController@getAllSummitsAttendees",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders()
        );
        return json_decode($response->getContent());
    }

    private static function summitIdsOf($page): array
    {
        // expand=summit replaces summit_id with the summit object
        $ids = array_map(function ($attendee) { return $attendee->summit_id ?? $attendee->summit->id; }, $page->data);
        sort($ids);
        return $ids;
    }

    public function testGetAllSummitsAttendeesByMemberIdSpansSummits(){
        $this->addMemberAttendeeOnSummit2();

        $page = $this->getAllSummitsAttendees([
            'filter' => 'member_id==' . self::$member->getId(),
            'expand' => 'summit,tickets,tickets.badge,tickets.ticket_type',
        ]);

        $this->assertResponseStatus(200);
        $this->assertEquals(2, $page->total);
        $this->assertEquals([self::$summit->getId(), self::$summit2->getId()], self::summitIdsOf($page));
        foreach ($page->data as $attendee) {
            $this->assertIsObject($attendee->summit);
        }
    }

    public function testGetAllSummitsAttendeesByEmail(){
        $this->addMemberAttendeeOnSummit2();

        $page = $this->getAllSummitsAttendees(['filter' => 'email==' . self::$member->getEmail()]);

        $this->assertResponseStatus(200);
        $this->assertEquals(2, $page->total);
        $this->assertEquals([self::$summit->getId(), self::$summit2->getId()], self::summitIdsOf($page));

        // attendee without a member, matched on its own email
        $page = $this->getAllSummitsAttendees(['filter' => [
            'email==memberless@test.com',
            'summit_id==' . self::$summit->getId(),
        ]]);

        $this->assertResponseStatus(200);
        $this->assertEquals(1, $page->total);
        $this->assertEquals('memberless@test.com', $page->data[0]->email);
    }

    public function testGetAllSummitsAttendeesBySummitIdList(){
        $this->addMemberAttendeeOnSummit2();

        $page = $this->getAllSummitsAttendees([
            'filter' => [
                sprintf('summit_id==%s||%s', self::$summit->getId(), self::$summit2->getId()),
                'first_name=@Sebas',
            ],
            'order' => '+summit_id',
        ]);

        $this->assertResponseStatus(200);
        $this->assertEquals([self::$summit->getId(), self::$summit2->getId()], array_values(array_unique(self::summitIdsOf($page))));
    }

    public function testGetAllSummitsAttendeesRequiresSelectiveFilter(){
        // no filter at all
        $this->getAllSummitsAttendees([]);
        $this->assertResponseStatus(412);

        // text search only
        $this->getAllSummitsAttendees(['filter' => 'first_name=@Sebas']);
        $this->assertResponseStatus(412);

        // selective filter inside an OR group
        $this->getAllSummitsAttendees(['filter' => 'member_id==' . self::$member->getId() . ',first_name=@Sebas']);
        $this->assertResponseStatus(412);

        // selective filter with a non equality operator
        $this->getAllSummitsAttendees(['filter' => 'email=@gmail.com']);
        $this->assertResponseStatus(412);

        // an or() main operator widens what the selective filter narrowed
        $this->getAllSummitsAttendees(['filter' => ['member_id==' . self::$member->getId(), 'or(first_name=@Sebas)']]);
        $this->assertResponseStatus(412);

        // selective filter ANDed with a text search
        $this->getAllSummitsAttendees(['filter' => ['member_id==' . self::$member->getId(), 'first_name=@Sebas']]);
        $this->assertResponseStatus(200);
    }

    public function testGetAllSummitsAttendeesSummitAdminOnlyGetsAllowedSummits(){
        $this->addMemberAttendeeOnSummit2();
        $this->actAsMemberOf(IGroup::SummitAdministrators);
        // scope the member to self::$summit only
        self::$summit_permission_group->addMember(self::$member);
        self::$em->persist(self::$summit_permission_group);
        self::$em->flush();
        $this->assertFalse(self::$member->isAdmin());

        $page = $this->getAllSummitsAttendees(['filter' => 'member_id==' . self::$member->getId()]);

        $this->assertResponseStatus(200);
        $this->assertEquals(1, $page->total);
        $this->assertEquals([self::$summit->getId()], self::summitIdsOf($page));

        // asking for the other summit explicitly does not get around it
        $page = $this->getAllSummitsAttendees(['filter' => 'summit_id==' . self::$summit2->getId()]);

        $this->assertResponseStatus(200);
        $this->assertEquals(0, $page->total);
    }

    public function testGetAllSummitsAttendeesSponsorForbidden(){
        $this->actAsMemberOf(IGroup::Sponsors);

        $this->getAllSummitsAttendees(['filter' => 'member_id==' . self::$member->getId()]);

        $this->assertResponseStatus(403);
    }
}
