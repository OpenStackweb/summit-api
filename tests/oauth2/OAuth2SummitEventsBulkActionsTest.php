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

use App\Models\Foundation\Main\IGroup;
use models\summit\SummitEvent;

class OAuth2SummitEventsBulkActionsTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    protected function setUp(): void
    {
        $this->setCurrentGroup(IGroup::TrackChairs);
        parent::setUp();
        self::$defaultMember = self::$member;
        self::insertSummitTestData();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    public function testUpdateEvents()
    {
        $events = self::$summit->getEvents();
        $this->assertGreaterThanOrEqual(2, $events->count());

        $event1 = $events->first();
        $event2 = $events->next();

        $params = [
            'id' => self::$summit->getId(),
        ];

        $data = [
           'events' => [
               [
                   'id' => $event1->getId(),
                   'title' => 'Bulk Updated Title 1'
               ],
               [
                   'id' => $event2->getId(),
                   'title' => 'Bulk Updated Title 2'
               ]
           ]
        ];

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvents",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $this->assertResponseStatus(201);
    }

    public function testGetEventByIdOR()
    {
        $events = self::$summit->getEvents();
        $this->assertGreaterThanOrEqual(2, $events->count());

        $event1 = $events->first();
        $event2 = $events->next();

        $params = [
            'id' => self::$summit->getId(),
            'filter' => [
                sprintf('id==%s,id==%s', $event1->getId(), $event2->getId()),
            ]
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders()
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events_response = json_decode($content);
        $this->assertNotNull($events_response);
        $this->assertGreaterThanOrEqual(1, $events_response->total);
    }

    public function testBulkUpdateEventsClearsPublishingDatesOnUnpublishedEvents()
    {
        $start_date = clone(self::$summit->getBeginDate());
        $end_date = (clone $start_date)->add(new \DateInterval("PT1H"));

        $event1 = new SummitEvent();
        $event1->setTitle(sprintf("Bulk Clear Dates Event 1 %s", str_random(16)));
        $event1->setAbstract("Bulk clear dates abstract 1");
        $event1->setCategory(self::$defaultTrack);
        $event1->setType(self::$defaultEventType);
        $event1->setLocation(self::$mainVenue);
        self::$summit->addEvent($event1);
        $event1->setStartDate($start_date);
        $event1->setEndDate($end_date);
        self::$em->persist($event1);

        $event2 = new SummitEvent();
        $event2->setTitle(sprintf("Bulk Clear Dates Event 2 %s", str_random(16)));
        $event2->setAbstract("Bulk clear dates abstract 2");
        $event2->setCategory(self::$defaultTrack);
        $event2->setType(self::$defaultEventType);
        $event2->setLocation(self::$mainVenue);
        self::$summit->addEvent($event2);
        $event2->setStartDate($start_date);
        $event2->setEndDate($end_date);
        self::$em->persist($event2);
        self::$em->flush();

        $event1_id = $event1->getId();
        $event2_id = $event2->getId();
        $expected_duration_1 = $event1->getDuration();
        $expected_duration_2 = $event2->getDuration();

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvents",
            ['id' => self::$summit->getId()],
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode([
                'events' => [
                    [
                        'id' => $event1_id,
                        'start_date' => null,
                        'end_date' => null,
                    ],
                    [
                        'id' => $event2_id,
                        'start_date' => null,
                        'end_date' => null,
                    ],
                ],
            ])
        );

        $this->assertResponseStatus(201);

        self::$em->clear();
        foreach ([$event1_id => $expected_duration_1, $event2_id => $expected_duration_2] as $id => $expected_duration) {
            $reFetched = self::$em->find(SummitEvent::class, $id);
            $this->assertNotNull($reFetched);
            $this->assertNull($reFetched->getStartDate());
            $this->assertNull($reFetched->getEndDate());
            $this->assertEquals(self::$mainVenue->getId(), $reFetched->getLocationId());
            $this->assertEquals($expected_duration, $reFetched->getDuration());
        }
    }

    public function testBulkUpdateEventsWithPublishedEventRollsBackDateClear()
    {
        $start_date = clone(self::$summit->getBeginDate());
        $end_date = (clone $start_date)->add(new \DateInterval("PT1H"));

        $unpublished = new SummitEvent();
        $unpublished->setTitle(sprintf("Bulk Rollback Unpublished %s", str_random(16)));
        $unpublished->setAbstract("Bulk rollback unpublished abstract");
        $unpublished->setCategory(self::$defaultTrack);
        $unpublished->setType(self::$defaultEventType);
        $unpublished->setLocation(self::$mainVenue);
        self::$summit->addEvent($unpublished);
        $unpublished->setStartDate($start_date);
        $unpublished->setEndDate($end_date);
        self::$em->persist($unpublished);

        $published = new SummitEvent();
        $published->setTitle(sprintf("Bulk Rollback Published %s", str_random(16)));
        $published->setAbstract("Bulk rollback published abstract");
        $published->setCategory(self::$defaultTrack);
        $published->setType(self::$defaultEventType);
        self::$summit->addEvent($published);
        $published->setStartDate($start_date);
        $published->setEndDate($end_date);
        $published->publish();
        self::$em->persist($published);
        self::$em->flush();

        $unpublished_id = $unpublished->getId();
        $published_id = $published->getId();
        $unpublished_start = $unpublished->getStartDate()->getTimestamp();
        $unpublished_end = $unpublished->getEndDate()->getTimestamp();
        $published_start = $published->getStartDate()->getTimestamp();
        $published_end = $published->getEndDate()->getTimestamp();

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvents",
            ['id' => self::$summit->getId()],
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode([
                'events' => [
                    [
                        'id' => $unpublished_id,
                        'start_date' => null,
                        'end_date' => null,
                    ],
                    [
                        'id' => $published_id,
                        'start_date' => null,
                        'end_date' => null,
                    ],
                ],
            ])
        );

        $this->assertResponseStatus(412);
        $this->assertStringContainsString('Unpublish it first', $response->getContent());

        self::$em->clear();
        $reFetchedUnpublished = self::$em->find(SummitEvent::class, $unpublished_id);
        $this->assertNotNull($reFetchedUnpublished->getStartDate());
        $this->assertNotNull($reFetchedUnpublished->getEndDate());
        $this->assertEquals($unpublished_start, $reFetchedUnpublished->getStartDate()->getTimestamp());
        $this->assertEquals($unpublished_end, $reFetchedUnpublished->getEndDate()->getTimestamp());

        $reFetchedPublished = self::$em->find(SummitEvent::class, $published_id);
        $this->assertTrue($reFetchedPublished->isPublished());
        $this->assertNotNull($reFetchedPublished->getStartDate());
        $this->assertNotNull($reFetchedPublished->getEndDate());
        $this->assertEquals($published_start, $reFetchedPublished->getStartDate()->getTimestamp());
        $this->assertEquals($published_end, $reFetchedPublished->getEndDate()->getTimestamp());
    }
}
