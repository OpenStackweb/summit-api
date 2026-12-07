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

use App\Jobs\ProcessScheduleEntityLifeCycleEvent;
use App\Events\ScheduleEntityLifeCycleEvent;
use App\Models\Foundation\Main\IGroup;
use Illuminate\Support\Facades\Queue;
use models\summit\SummitEvent;
use models\summit\SummitEventType;

/**
 * Class OAuth2ScheduleUpdateNoticeApiTest
 *
 * Regression coverage for admin saves that persisted a change but never emitted the
 * ScheduleEntityLifeCycleEvent UPDATE notice stream-api's schedule mirror relies on:
 *  - saving a session sent by Show Admin ("streaming_url": "" and "occupancy" on every PUT):
 *    the setters flag the entity with skipDateUpdate() even when nothing changed.
 *  - emptying a ManyToMany collection with PersistentCollection::clear(): the collection is
 *    snapshotted, so it is not dirty and Doctrine never schedules the owner for update.
 *
 * @package Tests
 */
final class OAuth2ScheduleUpdateNoticeApiTest extends ProtectedApiTestCase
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

    private function createUnpublishedSession(): SummitEvent
    {
        $event = new SummitEvent();
        $event->setTitle(sprintf("Schedule Notice Event %s", str_random(16)));
        $event->setAbstract(sprintf("Schedule Notice Event Abstract %s", str_random(16)));
        $event->setCategory(self::$defaultTrack);
        $event->setType(self::$defaultEventType);
        self::$summit->addEvent($event);
        self::$em->persist($event);
        self::$em->flush();
        $this->assertFalse($event->isPublished());
        return $event;
    }

    /**
     * @return ProcessScheduleEntityLifeCycleEvent[]
     */
    private function updateJobsFor(string $entity_type, int $entity_id): array
    {
        return Queue::pushed(ProcessScheduleEntityLifeCycleEvent::class, function ($job) use ($entity_type, $entity_id) {
            return $job->entity_operator === ScheduleEntityLifeCycleEvent::Operation_Update
                && $job->entity_type === $entity_type
                && $job->entity_id === $entity_id;
        })->all();
    }

    private function assertUpdateDispatched(string $entity_type, int $entity_id): void
    {
        // a save can flush more than once, so more than one notice is fine (the 2 s dedup absorbs it)
        $this->assertGreaterThanOrEqual
        (
            1,
            count($this->updateJobsFor($entity_type, $entity_id)),
            sprintf("Expected an UPDATE notice for %s %s", $entity_type, $entity_id)
        );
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

    public function testSaveUnpublishedSessionAsShowAdminEmitsUpdate(): void
    {
        $event = $this->createUnpublishedSession();
        $event_id = $event->getId();

        Queue::fake();

        // what Show Admin sends on every PUT of a session
        $this->putSession($event, [
            'title' => 'Title edited from Show Admin',
            'streaming_url' => '',
            'occupancy' => SummitEvent::OccupancyEmpty,
        ]);
        $this->assertResponseStatus(200);

        $this->assertUpdateDispatched('SummitEvent', $event_id);
    }

    public function testRoomOccupancyStepDoesNotEmitUpdate(): void
    {
        $event = $this->createUnpublishedSession();
        $event_id = $event->getId();

        Queue::fake();

        // what Show Admin's Room Occupancy page sends on a +/- step
        $this->putSession($event, [
            'id' => $event_id,
            'occupancy' => SummitEvent::Occupancy50_Percent,
        ]);
        $this->assertResponseStatus(200);

        $this->assertCount(0, $this->updateJobsFor('SummitEvent', $event_id), 'an occupancy step must keep not emitting the UPDATE notice');
    }

    public function testUpdateEventLiveInfoDoesNotEmitUpdate(): void
    {
        $event = $this->createUnpublishedSession();
        $event_id = $event->getId();

        Queue::fake();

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

        $this->assertCount(0, $this->updateJobsFor('SummitEvent', $event_id), 'live-info must keep not emitting the UPDATE notice');
    }

    public function testEmptyingTrackAccessLevelsEmitsUpdate(): void
    {
        $track = self::$defaultTrack;
        $track->clearAllowedAccessLevels();
        $track->addAllowedAccessLevel(self::$summit->getBadgeAccessLevelTypes()[0]);
        self::$em->persist($track);
        self::$em->flush();
        $track_id = $track->getId();
        $this->assertCount(1, $track->getAllowedAccessLevels());

        Queue::fake();

        $this->action
        (
            "PUT",
            "OAuth2SummitTracksApiController@updateTrackBySummit",
            ['id' => self::$summit->getId(), 'track_id' => $track_id],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode(['allowed_access_levels' => []])
        );
        $this->assertResponseStatus(201);

        $this->assertUpdateDispatched('PresentationCategory', $track_id);
    }

    public function testEmptyingSessionAllowedTicketTypesEmitsUpdate(): void
    {
        $event = $this->createUnpublishedSession();
        $event->addAllowedTicketType(self::$ticket_types[0]);
        self::$em->persist($event);
        self::$em->flush();
        $event_id = $event->getId();

        Queue::fake();

        $this->putSession($event, ['allowed_ticket_types' => []]);
        $this->assertResponseStatus(200);

        $this->assertUpdateDispatched('SummitEvent', $event_id);
    }

    public function testEmptyingEventTypeAllowedTicketTypesEmitsUpdate(): void
    {
        $event_type = new SummitEventType();
        $event_type->setType(sprintf("%s_eventtype", str_random(16)));
        $event_type->setColor('baba36');
        $event_type->addAllowedTicketType(self::$ticket_types[0]);
        self::$summit->addEventType($event_type);
        self::$em->persist(self::$summit);
        self::$em->flush();
        $event_type_id = $event_type->getId();

        Queue::fake();

        $this->action
        (
            "PUT",
            "OAuth2SummitsEventTypesApiController@updateEventTypeBySummit",
            ['id' => self::$summit->getId(), 'event_type_id' => $event_type_id],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'class_name' => SummitEventType::ClassName,
                'allowed_ticket_types' => [],
            ])
        );
        $this->assertResponseStatus(201);

        $this->assertUpdateDispatched('SummitEventType', $event_type_id);
    }

    // model level: nothing but the collection changes, so the owner is only scheduled for update
    // when the emptied collection is dirty (the HTTP flows above also touch other fields)

    public function testClearAllowedAccessLevelsOnTrackEmitsUpdate(): void
    {
        $track = self::$defaultTrack;
        $track->addAllowedAccessLevel(self::$summit->getBadgeAccessLevelTypes()[0]);
        self::$em->persist($track);
        self::$em->flush();

        Queue::fake();

        $track->clearAllowedAccessLevels();
        self::$em->flush();

        $this->assertCount(0, $track->getAllowedAccessLevels());
        $this->assertUpdateDispatched('PresentationCategory', $track->getId());
    }

    public function testClearAllowedTicketTypesOnSessionEmitsUpdate(): void
    {
        $event = $this->createUnpublishedSession();
        $event->addAllowedTicketType(self::$ticket_types[0]);
        self::$em->persist($event);
        self::$em->flush();

        Queue::fake();

        $event->clearAllowedTicketTypes();
        self::$em->flush();

        $this->assertCount(0, $event->getAllowedTicketTypes());
        $this->assertUpdateDispatched('SummitEvent', $event->getId());
    }

    public function testClearAllowedTicketTypesOnEventTypeEmitsUpdate(): void
    {
        $event_type = new SummitEventType();
        $event_type->setType(sprintf("%s_eventtype", str_random(16)));
        $event_type->setColor('baba36');
        $event_type->addAllowedTicketType(self::$ticket_types[0]);
        self::$summit->addEventType($event_type);
        self::$em->persist(self::$summit);
        self::$em->flush();

        Queue::fake();

        $event_type->clearAllowedTicketTypes();
        self::$em->flush();

        $this->assertCount(0, $event_type->getAllowedTicketTypes());
        $this->assertUpdateDispatched('SummitEventType', $event_type->getId());
    }
}
