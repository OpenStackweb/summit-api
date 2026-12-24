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
use models\summit\SummitEvent;

/**
 * Class OAuth2EventAllowFeedbackApiTest
 *
 * An event update changes allow_feedback only when its payload carries the field.
 * Show Admin's Room Occupancy page ({id, occupancy}) and PUT .../live-info send only their own
 * fields, so they must leave the flag as it was; a new event still starts with feedback off.
 *
 * @package Tests
 */
final class OAuth2EventAllowFeedbackApiTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    protected function setUp(): void
    {
        $this->current_group = IGroup::TrackChairs;
        parent::setUp();
        self::$defaultMember = self::$member;
        self::insertSummitTestData();
        self::$summit_permission_group->addMember(self::$member);
        self::$em->persist(self::$summit);
        self::$em->persist(self::$summit_permission_group);
        self::$em->flush();
    }

    public function tearDown(): void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    private function createSession(bool $allow_feedback): SummitEvent
    {
        $event = new SummitEvent();
        $event->setTitle(sprintf("Allow Feedback Event %s", str_random(16)));
        $event->setAbstract(sprintf("Allow Feedback Event Abstract %s", str_random(16)));
        $event->setCategory(self::$defaultTrack);
        $event->setType(self::$defaultEventType);
        $event->setAllowFeedBack($allow_feedback);
        self::$summit->addEvent($event);
        self::$em->persist($event);
        self::$em->flush();
        $this->assertEquals($allow_feedback, $event->getAllowFeedback());
        return $event;
    }

    private function putSession(SummitEvent $event, array $data)
    {
        return $this->action
        (
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            ['id' => self::$summit->getId(), 'event_id' => $event->getId()],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode($data)
        );
    }

    private function getSession(int $event_id)
    {
        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvent",
            ['id' => self::$summit->getId(), 'event_id' => $event_id],
            [], [], [],
            $this->getAuthHeaders()
        );
        $this->assertResponseStatus(200);
        return json_decode($response->getContent());
    }

    public function testOccupancyOnlyUpdateKeepsAllowFeedback(): void
    {
        $event = $this->createSession(true);
        $event_id = $event->getId();

        // what Show Admin's Room Occupancy page sends on a +/- step
        $this->putSession($event, [
            'id' => $event_id,
            'occupancy' => SummitEvent::Occupancy25_Percent,
        ]);
        $this->assertResponseStatus(200);

        $session = $this->getSession($event_id);
        $this->assertEquals(SummitEvent::Occupancy25_Percent, $session->occupancy);
        $this->assertTrue($session->allow_feedback);
    }

    public function testLiveInfoUpdateKeepsAllowFeedback(): void
    {
        $event = $this->createSession(true);
        $event_id = $event->getId();

        $this->action
        (
            "PUT",
            "OAuth2SummitEventsApiController@updateEventLiveInfo",
            ['id' => self::$summit->getId(), 'event_id' => $event_id],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'streaming_url' => 'https://streaming-url.test.org/live',
                'streaming_type' => 'LIVE',
            ])
        );
        $this->assertResponseStatus(200);

        $session = $this->getSession($event_id);
        $this->assertEquals('https://streaming-url.test.org/live', $session->streaming_url);
        $this->assertTrue($session->allow_feedback);
    }

    public function testOccupancyOnlyUpdateKeepsAllowFeedbackOff(): void
    {
        $event = $this->createSession(false);
        $event_id = $event->getId();

        $this->putSession($event, [
            'id' => $event_id,
            'occupancy' => SummitEvent::Occupancy50_Percent,
        ]);
        $this->assertResponseStatus(200);

        $this->assertFalse($this->getSession($event_id)->allow_feedback);
    }

    public function testUpdateWithAllowFeedbackFalseTurnsItOff(): void
    {
        $event = $this->createSession(true);
        $event_id = $event->getId();

        $this->putSession($event, ['allow_feedback' => false]);
        $this->assertResponseStatus(200);

        $this->assertFalse($this->getSession($event_id)->allow_feedback);
    }

    public function testUpdateWithAllowFeedbackTrueTurnsItOn(): void
    {
        $event = $this->createSession(false);
        $event_id = $event->getId();

        $this->putSession($event, ['allow_feedback' => true]);
        $this->assertResponseStatus(200);

        $this->assertTrue($this->getSession($event_id)->allow_feedback);
    }

    public function testCreateEventWithoutAllowFeedbackDefaultsToFalse(): void
    {
        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEvent",
            ['id' => self::$summit->getId()],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'title' => sprintf("Allow Feedback Created Event %s", str_random(16)),
                'description' => 'created without allow_feedback',
                'type_id' => self::$defaultEventType->getId(),
                'track_id' => self::$defaultTrack->getId(),
            ])
        );
        $this->assertResponseStatus(201);

        $event = json_decode($response->getContent());
        $this->assertTrue($event->id > 0);
        $this->assertFalse($event->allow_feedback);
    }

    public function testCreateEventWithAllowFeedbackTrueTurnsItOn(): void
    {
        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEvent",
            ['id' => self::$summit->getId()],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'title' => sprintf("Allow Feedback Created Event %s", str_random(16)),
                'description' => 'created with allow_feedback',
                'type_id' => self::$defaultEventType->getId(),
                'track_id' => self::$defaultTrack->getId(),
                'allow_feedback' => true,
            ])
        );
        $this->assertResponseStatus(201);

        $this->assertTrue(json_decode($response->getContent())->allow_feedback);
    }
}
