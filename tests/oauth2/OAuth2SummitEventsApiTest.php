<?php namespace Tests;
/**
 * Copyright 2018 OpenStack Foundation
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
use App\Jobs\Emails\IMailTemplatesConstants;
use App\Jobs\ProcessScheduleEntityLifeCycleEvent;
use App\Jobs\Emails\Schedule\PresentationActivitySpeakerChangeEmail;
use App\Models\Foundation\Main\IGroup;
use App\Services\Model\ISummitService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use models\summit\PresentationSpeaker;
use models\summit\PresentationType;
use models\utils\SilverstripeBaseModel;
use services\model\IPresentationService;
use models\summit\Presentation;
use models\summit\SummitEvent;

final class OAuth2SummitEventsApiTest extends ProtectedApiTestCase
{

    use InsertSummitTestData;

    use InsertOrdersTestData;

    protected function setUp():void
    {
        $this->current_group = IGroup::TrackChairs;
        parent::setUp();
        self::$defaultMember = self::$member;
        self::$defaultMember2 = self::$member2;
        self::insertSummitTestData();
        self::InsertOrdersTestData();
        Config::set('cfp.speaker_change_notification_email', 'speaker-changes@test.com');
    }

    private function collectDispatchedChangeActions(): array
    {
        $actions = [];
        Queue::assertPushed(PresentationActivitySpeakerChangeEmail::class, function ($job) use (&$actions) {
            $ref = new \ReflectionClass($job);
            $prop = $ref->getProperty('payload');
            $prop->setAccessible(true);
            $payload = $prop->getValue($job);
            $actions[] = [
                'role' => $payload[IMailTemplatesConstants::activity_change_role],
                'action' => $payload[IMailTemplatesConstants::activity_change_action],
            ];
            return true;
        });
        return $actions;
    }

    public function tearDown():void
    {
        \Mockery::close();
        self::clearOrdersTestData();
        self::clearSummitTestData();
        parent::tearDown();
    }

    public function testAddPublishableEvent($start_date = 1477645200, $end_date = 1477647600, $location_id = 0)
    {


        $this->markTestSkipped('Skipped test: needs review');

        $params = [
            'id' => self::$summit->getId(),
        ];

        $data = [
            'title'         => 'Neutron: tbd',
            'description'    => 'TBD',
            'allow_feedback' => true,
            'type_id'        => self::$defaultPresentationType->getId(),
            'tags'           => ['Neutron'],
            'track_id'       => self::$defaultTrack->getId(),
            'speakers'       => [self::$defaultMember->getSpeaker()->getId()],
        ];

        if($start_date > 0){
            $data['start_date'] = $start_date;
        }

        if($end_date > 0){
            $data['end_date'] = $end_date;
        }

        if($location_id > 0){
            $data['location_id'] = $location_id;
        }

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEvent",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $event = json_decode($content);
        $this->assertTrue($event->id > 0);
        return $event;
    }

    public function testAddNonPublishableEventWithScheduledDates($start_date = 1477645200, $end_date = 1477647600, $location_id = 0)
    {
        $this->markTestSkipped('Skipped test: needs review');


        $params = [
            'id' => self::$summit->getId(),
        ];

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $data = array
        (
            'title'         => 'Neutron: tbd',
            'description'    => 'TBD',
            'allow_feedback' => true,
            'type_id'        => self::$allow2VotePresentationType->getId(),
            'tags'           => ['Neutron'],
            'track_id'       => self::$defaultTrack->getId()
        );

        if($start_date > 0){
            $data['start_date'] = $start_date;
        }

        if($end_date > 0){
            $data['end_date'] = $end_date;
        }

        if($location_id > 0){
            $data['location_id'] = $location_id;
        }

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEvent",
            $params,
            array(),
            array(),
            array(),
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(412);
        $error = json_decode($content);
    }

    public function testAddNonPublishableEventWithScheduledDatesAndLocation()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [
            'id' => self::$summit->getId(),
        ];

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $start_date  = clone(self::$summit->getBeginDate());
        $end_date    = clone($start_date);
        $end_date =    $end_date->add(new \DateInterval("P1D"));
        $data = array
        (
            'title'         => 'Neutron: tbd',
            'description'    => 'TBD',
            'allow_feedback' => true,
            'type_id'        => self::$allow2VotePresentationType->getId(),
            'tags'           => ['Neutron'],
            'track_id'       => self::$defaultTrack->getId(),
            'start_date' => $start_date->getTimestamp(),
            'end_date' => $end_date->getTimestamp(),
            'location_id' => self::$mainVenue->getId()
        );

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEvent",
            $params,
            array(),
            array(),
            array(),
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(412);
        $error = json_decode($content);
    }

    public function testAddNonPublishableEvent()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [
            'id' => self::$summit->getId(),
        ];

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $start_date  = clone(self::$summit->getBeginDate());
        $end_date    = clone($start_date);
        $end_date =    $end_date->add(new \DateInterval("P1D"));
        $data = array
        (
            'title'         => 'Neutron: tbd',
            'description'    => 'TBD',
            'allow_feedback' => true,
            'type_id'        => self::$allow2VotePresentationType->getId(),
            'tags'           => ['Neutron'],
            'track_id'       => self::$defaultTrack->getId(),
        );

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEvent",
            $params,
            array(),
            array(),
            array(),
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $event = json_decode($content);
        $this->assertTrue($event->id > 0);

        $params = array
        (
            'id'         => self::$summit->getId(),
            'event_id'   => $event->id,
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "PUT",
            "OAuth2SummitEventsApiController@publishEvent",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $this->assertResponseStatus(201);
        $content = $response->getContent();

        $event = json_decode($content);
        $this->assertTrue($event->id > 0);
        $this->assertTrue(is_null($event->start_date));
        $this->assertTrue($event->is_published == true);
    }

    public function testPostEventRSVPTemplateUnExistent()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => self::$summit->getId(),
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $data = array
        (
            'title'            => 'Neutron: tbd',
            'description'      => 'TBD',
            'allow_feedback'   => true,
            'type_id'        => self::$allow2VotePresentationType->getId(),
            'tags'           => ['Neutron'],
            'track_id'       => self::$defaultTrack->getId(),
            'rsvp_template_id' => 1,
        );


        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEvent",
            $params,
            array(),
            array(),
            array(),
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(412);
    }

    public function testPostEventRSVPTemplate($summit_id = 23, $location_id = 0, $type_id = 124, $track_id = 208, $start_date = 0, $end_date = 0)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => $summit_id,
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $data = array
        (
            'title'            => 'Neutron: tbd',
            'description'      => 'TBD',
            'allow_feedback'   => true,
            'type_id'          => $type_id,
            'tags'             => ['Neutron'],
            'track_id'         => $track_id,
            'rsvp_template_id' => 12,
        );

        if($start_date > 0){
            $data['start_date'] = $start_date;
        }

        if($end_date > 0){
            $data['end_date'] = $end_date;
        }

        if($location_id > 0){
            $data['location_id'] = $location_id;
        }

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEvent",
            $params,
            array(),
            array(),
            array(),
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $event = json_decode($content);
        $this->assertTrue($event->id > 0);
        $this->assertTrue(!$event->rsvp_external);
        return $event;
    }

    public function testPostPresentationFail412($start_date = 1461510000, $end_date = 1461513600)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [
            'id' => self::$summit->getId(),
        ];

        $data = [
            'title' => 'test presentation BCN',
            'description' => 'test presentation BCN',
            'allow_feedback' => true,
            'type_id' => 86,
            'tags' => ['tag#1', 'tag#2']
        ];

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEvent",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $this->assertResponseStatus(412);
    }

    public function testPostPresentation()
    {
        $params = [
            'id' => self::$summit->getId(),
        ];

        $data = [
            'title' => 'test presentation BCN',
            'description' => 'test presentation BCN',
            'allow_feedback' => true,
            'type_id' => self::$defaultPresentationType->getId(),
            'track_id' => self::$defaultTrack->getId(),
            'tags' => ['tag#1', 'tag#2'],
            'speakers' => [self::$defaultMember->getSpeaker()->getId()],
        ];

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEvent",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $this->assertResponseStatus(201);

        $content = $response->getContent();
        $presentation = json_decode($content);

        $this->assertTrue($presentation->id > 0);
        $this->assertEquals(SummitEvent::SOURCE_ADMIN, $presentation->submission_source);
        return $presentation;
    }

    public function testUpdateEvent()
    {

        $params = [
            'id' => self::$summit->getId(),
            'event_id' => self::$summit->getPresentations()[0]->getId(),
            'expand' => 'allowed_ticket_types'
        ];

        $data =[
            'title' => 'Using HTTPS to Secure OpenStack Services Update',
            'allowed_ticket_types' => [
                self::$summit->getTicketTypes()[0]->getId(),
                self::$summit->getTicketTypes()[1]->getId(),
            ]
        ];

        $response = $this->action
        (
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $this->assertResponseStatus(200);
        $content = $response->getContent();
        $event = json_decode($content);
        $this->assertTrue($event->id > 0);
        $this->assertTrue(count($event->allowed_ticket_types) == 2);
        return $event;

    }

    public function testUpdateEventSpeakersQueuesChangeNotificationOnPublishedPresentation()
    {
        $presentation = self::$summit->getPresentations()[0];
        $this->assertTrue($presentation->isPublished());
        $old_speaker_id = self::$defaultSpeaker->getId();

        $newSpeaker = new PresentationSpeaker();
        $newSpeaker->setFirstName('New');
        $newSpeaker->setLastName('Speaker');
        $newSpeaker->setBio('New speaker bio');
        self::$em->persist($newSpeaker);
        self::$em->flush();

        $params = [
            'id' => self::$summit->getId(),
            'event_id' => $presentation->getId(),
        ];

        $data = [
            'speakers' => [$newSpeaker->getId()],
        ];

        Queue::fake();

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $this->assertResponseStatus(200);

        $actions = $this->collectDispatchedChangeActions();
        $this->assertCount(2, $actions);
        $this->assertContains(['role' => 'Speaker', 'action' => 'Added'], $actions);
        $this->assertContains(['role' => 'Speaker', 'action' => 'Removed'], $actions);

        // re-saving the identical speakers array queues nothing additional
        Queue::fake();

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $this->assertResponseStatus(200);
        Queue::assertNotPushed(PresentationActivitySpeakerChangeEmail::class);
    }

    public function testUpdateEventModeratorQueuesChangeNotificationOnPublishedPresentation()
    {
        $moderatorType = new PresentationType();
        $moderatorType->setType('TEST MODERATED PRESENTATION TYPE ' . str_random(8));
        $moderatorType->setMinSpeakers(1);
        $moderatorType->setMaxSpeakers(3);
        $moderatorType->setMinModerators(0);
        $moderatorType->setMaxModerators(1);
        $moderatorType->setUseSpeakers(true);
        $moderatorType->setShouldBeAvailableOnCfp(true);
        $moderatorType->setAreSpeakersMandatory(false);
        $moderatorType->setUseModerator(true);
        $moderatorType->setIsModeratorMandatory(false);
        $moderatorType->setAllowsLocationTimeframeCollision(true);
        $moderatorType->setAllowsSpeakerEventCollision(true);
        $moderatorType->setBlackoutTimes('Final');
        self::$summit->addEventType($moderatorType);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $oldModerator = new PresentationSpeaker();
        $oldModerator->setFirstName('Old');
        $oldModerator->setLastName('Moderator');
        $oldModerator->setBio('Old moderator bio');
        self::$em->persist($oldModerator);

        $newModerator = new PresentationSpeaker();
        $newModerator->setFirstName('New');
        $newModerator->setLastName('Moderator');
        $newModerator->setBio('New moderator bio');
        self::$em->persist($newModerator);
        self::$em->flush();

        $start_date = new \DateTime('now', new \DateTimeZone('UTC'));
        $end_date = (clone $start_date)->add(new \DateInterval('PT1H'));

        $presentation = new Presentation();
        self::$summit->addEvent($presentation);
        $presentation->setTitle('Moderated Presentation ' . str_random(8));
        $presentation->setAbstract('Moderated presentation abstract');
        $presentation->setCategory(self::$defaultTrack);
        $presentation->setType($moderatorType);
        $presentation->setProgress(Presentation::PHASE_COMPLETE);
        $presentation->setStatus(Presentation::STATUS_RECEIVED);
        $presentation->setStartDate($start_date);
        $presentation->setEndDate($end_date);
        $presentation->addSpeaker(self::$defaultSpeaker);
        $presentation->setModerator($oldModerator);
        self::$em->persist($presentation);
        self::$em->flush();
        $presentation->publish();
        self::$em->persist($presentation);
        self::$em->flush();

        $this->assertTrue($presentation->isPublished());

        $params = [
            'id' => self::$summit->getId(),
            'event_id' => $presentation->getId(),
        ];

        $data = [
            'moderator_speaker_id' => $newModerator->getId(),
        ];

        Queue::fake();

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $this->assertResponseStatus(200);

        $actions = $this->collectDispatchedChangeActions();
        $this->assertCount(2, $actions);
        $this->assertContains(['role' => 'Moderator', 'action' => 'Added'], $actions);
        $this->assertContains(['role' => 'Moderator', 'action' => 'Removed'], $actions);
    }

    public function testUpdateEventSpeakersDoNotQueueChangeNotificationOnNonPublishedPresentation()
    {
        $presentation = self::$summit->getPresentations()[2];
        $presentation->unPublish();
        self::$em->persist($presentation);
        self::$em->flush();
        $this->assertFalse($presentation->isPublished());

        $newSpeaker = new PresentationSpeaker();
        $newSpeaker->setFirstName('New');
        $newSpeaker->setLastName('SpeakerNotPublished');
        $newSpeaker->setBio('New speaker bio');
        self::$em->persist($newSpeaker);
        self::$em->flush();

        $params = [
            'id' => self::$summit->getId(),
            'event_id' => $presentation->getId(),
        ];

        $data = [
            'speakers' => [$newSpeaker->getId()],
        ];

        Queue::fake();

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $this->assertResponseStatus(200);
        Queue::assertNotPushed(PresentationActivitySpeakerChangeEmail::class);
    }

    public function testUpdateEventModeratorDoesNotQueueChangeNotificationOnNonPublishedPresentation()
    {
        $moderatorType = new PresentationType();
        $moderatorType->setType('TEST MODERATED PRESENTATION TYPE NOT PUBLISHED ' . str_random(8));
        $moderatorType->setMinSpeakers(1);
        $moderatorType->setMaxSpeakers(3);
        $moderatorType->setMinModerators(0);
        $moderatorType->setMaxModerators(1);
        $moderatorType->setUseSpeakers(true);
        $moderatorType->setShouldBeAvailableOnCfp(true);
        $moderatorType->setAreSpeakersMandatory(false);
        $moderatorType->setUseModerator(true);
        $moderatorType->setIsModeratorMandatory(false);
        $moderatorType->setAllowsLocationTimeframeCollision(true);
        $moderatorType->setAllowsSpeakerEventCollision(true);
        $moderatorType->setBlackoutTimes('Final');
        self::$summit->addEventType($moderatorType);
        self::$em->persist(self::$summit);
        self::$em->flush();

        $oldModerator = new PresentationSpeaker();
        $oldModerator->setFirstName('Old');
        $oldModerator->setLastName('ModeratorNotPublished');
        $oldModerator->setBio('Old moderator bio');
        self::$em->persist($oldModerator);

        $newModerator = new PresentationSpeaker();
        $newModerator->setFirstName('New');
        $newModerator->setLastName('ModeratorNotPublished');
        $newModerator->setBio('New moderator bio');
        self::$em->persist($newModerator);
        self::$em->flush();

        $presentation = new Presentation();
        self::$summit->addEvent($presentation);
        $presentation->setTitle('Non-Published Moderated Presentation ' . str_random(8));
        $presentation->setAbstract('Non-published moderated presentation abstract');
        $presentation->setCategory(self::$defaultTrack);
        $presentation->setType($moderatorType);
        $presentation->setProgress(Presentation::PHASE_COMPLETE);
        $presentation->setStatus(Presentation::STATUS_RECEIVED);
        $presentation->addSpeaker(self::$defaultSpeaker);
        $presentation->setModerator($oldModerator);
        self::$em->persist($presentation);
        self::$em->flush();

        $this->assertFalse($presentation->isPublished());

        $params = [
            'id' => self::$summit->getId(),
            'event_id' => $presentation->getId(),
        ];

        $data = [
            'moderator_speaker_id' => $newModerator->getId(),
        ];

        Queue::fake();

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $this->assertResponseStatus(200);
        Queue::assertNotPushed(PresentationActivitySpeakerChangeEmail::class);
    }

    public function testUpdateEventsRollsBackWithoutQueuingChangeNotificationsWhenABatchMemberFails()
    {
        $presentation = self::$summit->getPresentations()[3];
        $this->assertTrue($presentation->isPublished());

        $newSpeaker = new PresentationSpeaker();
        $newSpeaker->setFirstName('New');
        $newSpeaker->setLastName('SpeakerBulkRollback');
        $newSpeaker->setBio('New speaker bio');
        self::$em->persist($newSpeaker);
        self::$em->flush();

        $otherPresentation = self::$summit->getPresentations()[4];

        $data = [
            'events' => [
                [
                    'id' => $presentation->getId(),
                    'speakers' => [$newSpeaker->getId()],
                ],
                [
                    // existing event, but a nonexistent track_id: SummitService::saveOrUpdateEvent
                    // throws a clean EntityNotFoundException here, forcing the whole bulk
                    // transaction to roll back
                    'id' => $otherPresentation->getId(),
                    'track_id' => 999999999,
                ],
            ],
        ];

        Queue::fake();

        $mock_context = \Mockery::mock(\models\oauth2\IResourceServerContext::class);
        $mock_context->shouldReceive('getCurrentUser')->andReturn(self::$defaultMember2);
        $this->app->instance('resource_server_context', $mock_context);

        $service = App::make(\services\model\ISummitService::class);

        $threw = false;
        try {
            $service->updateEvents(self::$summit, $data, false);
        } catch (\Exception $ex) {
            $threw = true;
        }

        $this->assertTrue($threw, 'updateEvents was expected to throw for the nonexistent track_id in the batch.');
        Queue::assertNotPushed(PresentationActivitySpeakerChangeEmail::class);
    }

    public function testUpdateDraftEventDoesNotCompleteIncompletePresentation()
    {
        $presentation = new Presentation();
        self::$summit->addEvent($presentation);
        $presentation->setTitle("Incomplete Draft Presentation");
        $presentation->setAbstract("Draft abstract");
        $presentation->setCategory(self::$defaultTrack);
        $presentation->setType(self::$defaultPresentationType);
        $presentation->setProgress(Presentation::PHASE_SUMMARY);
        self::$em->persist($presentation);
        self::$em->flush();

        $params = [
            'id'       => self::$summit->getId(),
            'event_id' => $presentation->getId(),
        ];

        $data = [
            'title' => 'Updated Draft Title',
        ];

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateDraftEvent",
            $params,
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode($data)
        );

        $this->assertResponseStatus(200);
        $content = $response->getContent();
        $event = json_decode($content);
        $this->assertEquals('Updated Draft Title', $event->title);
        $this->assertNotEquals(Presentation::PHASE_COMPLETE, $event->progress);
        $this->assertNotEquals(Presentation::STATUS_RECEIVED, $event->status);
    }

    public function testUpdateDraftEventOnPublishedPresentationReturns412()
    {
        $presentation = self::$presentations[0];

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateDraftEvent",
            [
                'id'       => self::$summit->getId(),
                'event_id' => $presentation->getId(),
            ],
            [],
            [],
            [],
            $this->getAuthHeaders(),
            json_encode(['title' => 'Should Not Update'])
        );

        $this->assertResponseStatus(412);
    }

    public function testPublishEvent($start_date = 1509789600, $end_date = 1509791400)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $event = $this->testPostEvent($summit_id = 23, $location_id = 0, $type_id = 124, $track_id = 206, $start_date, $end_date);
        unset($event->tags);

        $params = array
        (
            'id'         => $summit_id,
            'event_id'   => $event->id,
            'start_date' => $start_date,
            'end_date'   => $end_date
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "PUT",
            "OAuth2SummitEventsApiController@publishEvent",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $this->assertResponseStatus(204);

        return $event;
    }

    public function testPublishEventOnTimeRestrictedLocation($start_date = 1677764037, $end_date = 1682861637)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id'         => 3589,
            'event_id'   => 116320,
            'start_date' => $start_date,
            'end_date'   => $end_date,
            'opening_hour' => 1300,
            'closing_hour' => 1900
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "PUT",
            "OAuth2SummitEventsApiController@publishEvent",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(204);
        $event = json_decode($content);
        $this->assertTrue($event->id > 0);
        return $event;
    }

    public function testUpdateEventOccupancy(){

        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 23,
            'event_id' => 20345,
        );

        $data = [
            'occupancy' => '25%'
        ];

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            $params,
            array(),
            array(),
            array(),
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $event = json_decode($content);
        $this->assertTrue($event->id > 0);
        return $event;
    }

    public function testUnPublishEvent()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $event = $this->testPublishEvent(1461529800, 1461533400);

        $params = array
        (
            'id' => 6,
            'event_id' => $event->getId(),
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "DELETE",
            "OAuth2SummitEventsApiController@unPublishEvent",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $this->assertResponseStatus(204);

        return $event;
    }

    public function testDeleteEvent($summit_id = 23, $event_id = 0)
    {
        $this->markTestSkipped('Skipped test: needs review');

        if($event_id == 0) {
            $event = $this->testPostEvent($summit_id, $location_id = 0 , 117, 151, 0 , 0);
            $event_id = $event->id;
        }

        $params = [

            'id'       => $summit_id,
            'event_id' => $event_id,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "DELETE",
            "OAuth2SummitEventsApiController@deleteEvent",
            $params,
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(204);
        //return $event;
    }

    public function testCurrentSummitEventsWithFilter($summit_id=27)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [
            'id'       => $summit_id,
            "expand"   => "speakers,type",
            "page"     =>  1,
            "per_page" => 10,
            "filter"   =>  "title=@Project Leaders,abstract=@Project Leaders,tags=@Project Leaders,speaker=@Project Leaders,speaker_email=@Project Leaders,id==Project Leaders",
            "order"    => "+id"
        ];

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testCurrentSummitEventsWithFilterCSV()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 31,
            //'expand' => 'feedback',
            /*'filter' => [
                'published==1'
            ]*/
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEventsCSV",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $csv = $response->getContent();
        $this->assertResponseStatus(200);


        $this->assertTrue(!empty($csv));
    }

    public function testCurrentSelectionMotiveSummitEvents()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => self::$summit->getId(),
            'filter'=> [
                'selection_status==selected||rejected||alternate'
            ]
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testCurrentSummitEventsBySummitType()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 6,
            'expand' => 'feedback',
            'filter' => array
            (
                'summit_type_id==1',
            )
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    /**
     * @param string $filter the filter as PHP hands it over, after its own decode of the query string
     */
    private function getScheduledEventsWithFilter(string $filter)
    {
        $params = [
            'id'     => self::$summit->getId(),
            'filter' => $filter,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        return $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvents",
            $params,
            [],
            [],
            [],
            $headers
        );
    }

    public function testGetScheduledEventsFilterInvalidUtf8Value()
    {
        // title=@%25DA on the wire
        $this->getScheduledEventsWithFilter('title=@%DA');
        $this->assertResponseStatus(412);
    }

    public function testGetScheduledEventsFilterEmojiValue()
    {
        $this->getScheduledEventsWithFilter("title=@\u{1F600}");
        $this->assertResponseStatus(412);
    }

    public function testCurrentSummitPublishedEventsBySummitType()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [

            'id' => 6,
            'expand' => 'feedback,location,location.venue,location.floor',
            'filter' => [
                'summit_type_id==2',
            ]
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    /**
     * @param int $summit_id
     * @param string $level
     */
    public function testGetScheduledEventsBySummitAndLevel($summit_id = 27, $level = 'N/A')
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [

            'id' => $summit_id,
            'expand' => 'feedback,location,location.venue,location.floor',
            'filter' => [
                "level=={$level}"
            ]
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    /**
     * @param int $summit_id
     */
    public function testGetScheduledEventsBySummit($summit_id = 27)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [

            'id' => $summit_id,
            'expand' => 'type,track,location,location.venue,location.floor',
            'page' => 2,
            'per_page' => 100,
            'order'  => '+start_date'
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetScheduledEventsTags($summit_id = 27)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [

            'id' => $summit_id,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEventsTags",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $tags = json_decode($content);
        $this->assertTrue(!is_null($tags));
    }

    public function testGetORSpeakers($summit_id=24)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => $summit_id,
            'filter' => [
                'speaker_id==13987,speaker_id==12765'
            ]
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvents",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testCurrentSummitPublishedEventsSummitTypeDesign()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 6,
            'expand' => 'location',
            'filter' => array
            (
                "summit_type_id==2",
                "tags=@Magnum"
            )
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testCurrentSummitEventsBySummitTypeOR()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 'current',
            'expand' => 'feedback',
            'filter' => array
            (
                'summit_type_id==2,tags=@Trove',
            )
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testCurrentSummitEventsBySummitTypeAND()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 'current',
            'expand' => 'feedback',
            'filter' => array
            (
                'summit_type_id==2',
                'tags=@Trove',
            ),
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testCurrentSummitEventsByEventType()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 'current',
            'expand' => 'feedback',
            'filter' => array
            (
                'event_type_id==4',
            )
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetScheduleEmptySpotsBySummit()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $summit_repository   = EntityManager::getRepository(\models\summit\Summit::class);
        $summit              = $summit_repository->getById(25);
        $summit_time_zone    = $summit->getTimeZone();
        $start_datetime      = new \DateTime( "2018-11-10 07:00:00", $summit_time_zone);
        $end_datetime        = new \DateTime("2018-11-10 22:00:00", $summit_time_zone);
        $start_datetime_unix = $start_datetime->getTimestamp();
        $end_datetime_unix   = $end_datetime->getTimestamp();

        $params = [

            'id' => 25,
            'filter' =>
                [
                    'location_id==391',
                    'start_date>='.$start_datetime_unix,
                    'end_date<='.$end_datetime_unix,
                    'gap>=30',
                ],
        ];

        $headers = [

            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduleEmptySpots",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $gaps = json_decode($content);
        $this->assertTrue(!is_null($gaps));
    }

    public function testGetUnpublishedEventBySummit()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [

            'id' => 23,
            'filter' =>
                [
                    'selection_status==lightning-alternate',
                    'event_type_id==117',
                    'title=@test,abstract=@test,social_summary=@test,tags=@test,speaker=@test'
                ],
            'expand' => 'speakers',
        ];

        $headers = [

            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getUnpublishedEvents",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetUnpublishedEventBySummiOrderedByTrackSelChair($summit_id=27)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [

            'id' => $summit_id,
            'order' => '+trackchairsel',
            'filter' =>
                [
                    'track_id==314',
                    'selection_status==accepted',
                ],
            'expand' => 'speakers',
        ];

        $headers = [

            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getUnpublishedEvents",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetUnpublishedEventBySummitOrderByTrack($summit_id=26)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [

            'id' => $summit_id,
            'order' => '+track',
            'expand' => 'speakers',
        ];

        $headers = [

            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getUnpublishedEvents",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetAllEvents(){
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => self::$summit->getId(),
            'page' => 1,
            'per_page' => 5,
            'filter' => [
                'published==1',
                'type_allows_attendee_vote==1',
            ],
            'order' => 'random'
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetEventsByMediaUploadWithType(){
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => self::$summit->getId(),
            'page' => 1,
            'per_page' => 5,
            'filter' => [
                'has_media_upload_with_type==57'
            ],
            'order' => 'random'
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetAllPresentations(){
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => self::$summit->getId(),
            'page' => 1,
            'per_page' => 5,
            'order' => 'random'
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getAllPresentations",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }


    public function testGetAllVoteablePresentations(){
        $this->markTestSkipped('Skipped test: needs review');

        $service = App::make(IPresentationService::class);
        $summitPresentations = self::$summit->getPresentations();
        for ($i = 0; $i < count($summitPresentations); $i++) {
            $presentation = $summitPresentations[$i];
            $service->castAttendeeVote(self::$summit, self::$defaultMember, $presentation->getId());
            if (self::$defaultMember2 != null && $i % 3 == 0) {
                $service->castAttendeeVote(self::$summit, self::$defaultMember2, $presentation->getId());
            }
        }

        $start_datetime      = new \DateTime( 'now', new \DateTimeZone(SilverstripeBaseModel::DefaultTimeZone));
        $start_datetime->setTime(0,0,0);
        $end_datetime        = clone $start_datetime;
        $end_datetime->setTime(23,59,59);

        $params = array
        (
            'id' => self::$summit->getId(),
            'page' => 1,
            'per_page' => 5,
            'expand' => 'voters',
            'fields' => 'id,title,votes_count,voters.first_name,voters.last_name,voters.email',
            'relations'=> 'voters.none',
            'filter' => [
                'published==1',
                'presentation_attendee_vote_date>='.$start_datetime->getTimestamp(),
                'presentation_attendee_vote_date<='.$end_datetime->getTimestamp(),
            ],
            'order' => '-votes_count'
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getAllVoteablePresentationsV2",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetAllScheduledEventsUsingOrder()
    {

        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => self::$summit->getId(),
            'page' => 1,
            'per_page' => 5,
            'order' => 'random'
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetAllScheduledEvents()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => self::$summit->getId(),
            'page' => 1,
            'per_page' => 10,
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testCurrentSummitEventsByEventTypeExpandLocation($summit_id = 7)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => $summit_id,
            'expand' => 'feedback,location',
            'filter' => array
            (
                'event_type_id==91',
            )
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetSummitEventsExpandSpeaker()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => self::$summit->getId(),
            'expand' => 'speaker,type',
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetEvent()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 2941,
            'event_id' => 91941,
            'expand' => 'speakers',
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvent",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetPublishedEventFields()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 7,
            'event_id' => 17300,
            'fields' => 'id, avg_feedback_rate, head_count',
            'relations' => 'metrics'
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvent",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetPublishedEventFieldsNotExists()
    {

        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 6,
            'event_id' => 8900,
            'fields' => 'id_test',
            'relations' => 'none'
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvent",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetPublishedEvent()
    {

        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 6,
            'event_id' => 8900,
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );


        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getScheduledEvent",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testGetMeEventFeedback()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $this->testAddFeedback2Event();

        $params = array
        (
            'id' => 6,
            'event_id' => 9454,
            'attendee_id' => 'me',
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEventFeedback",
            $params,
            array('expand' => 'owner'),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $feedback = json_decode($content);
        $this->assertTrue(!is_null($feedback));
    }

    public function testGetEventFeedback()
    {
        $this->markTestSkipped('Skipped test: needs review');

        //$this->testAddFeedback2Event();

        $params = array
        (
            'id' => 7,
            'event_id' => 17300,
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEventFeedback",
            $params,
            array('expand' => 'owner'),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $feedback = json_decode($content);
        $this->assertTrue(!is_null($feedback));

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEventFeedback",
            $params,
            array('expand' => 'owner'),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $feedback = json_decode($content);
        $this->assertTrue(!is_null($feedback));
    }

    public function testUpdateFeedback2EventByMember($summit_id = 27, $event_id = 24340)
    {
        $this->markTestSkipped('Skipped test: needs review');

        //$this->testAddFeedback2EventByMember($summit_id, $event_id);
        $params = array
        (
            'id'       => $summit_id,
            'event_id' => $event_id,
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $feedback_data = array
        (
            'rate' => 3,
            'note' => 'update',
        );

        $response = $this->action
        (
            "PUT",
            "OAuth2SummitEventsApiController@updateMyEventFeedbackReturnId",
            $params,
            array(),
            array(),
            array(),
            $headers,
            json_encode($feedback_data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);

    }

    public function testAddFeedback2Event()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => 7,
            'event_id' => 17300,
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $feedback_data = array
        (
            'rate' => 10,
            'note' => 'nice presentation, wow!',
            'attendee_id' => 'me'
        );

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addEventFeedback",
            $params,
            array(),
            array(),
            array(),
            $headers,
            json_encode($feedback_data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);

    }

    public function testAddFeedback2EventByMember($summit_id = 27, $event_id = 24340)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id'       => $summit_id,
            'event_id' => $event_id,
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $feedback_data = array
        (
            'rate' => 5,
        );

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@addMyEventFeedbackReturnId",
            $params,
            array(),
            array(),
            array(),
            $headers,
            json_encode($feedback_data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(204);
    }

    public function testCloneEvent($summit_id = 3693, $event_id= 119634)
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = [

            'id' => $summit_id,
            'event_id' => $event_id,
        ];

        $headers = [

            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@cloneEvent",
            $params,
            [], [], [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $event = json_decode($content);
        $this->assertTrue($event->id > 0);
        return $event;
    }


    /**
     * @param int $summit_id
     * @param int $event_id
     */
    public function testShareEvent($summit_id = 27, $event_id = 24344){

        $this->markTestSkipped('Skipped test: needs review');

        $params = [
            'id' => $summit_id,
            'event_id' => $event_id,
        ];

        $headers = [

            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $payload = [
            'from' => 'smarcet@gmail.com',
            'to'   => 'smarcet@gmail.com',
        ];

        $response = $this->action
        (
            "POST",
            "OAuth2SummitEventsApiController@shareScheduledEventByEmail",
            $params,
            [], [], [],
            $headers,
            json_encode($payload)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
    }

    public function testCastVote(){
        $this->markTestSkipped('Skipped test: needs review');

        $presentation = self::$presentations[count(self::$presentations) - 1];
        $params = [
            'id' => self::$summit->getId(),
            'presentation_id' => $presentation->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $payload = [
        ];

        $response = $this->action
        (
            "POST",
            "OAuth2PresentationApiController@castAttendeeVote",
            $params,
            [], [], [],
            $headers,
            json_encode($payload)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
    }

    public function testCurrentSummitEventsFilteredByDuration()
    {
        $this->markTestSkipped('Skipped test: needs review');

        $params = array
        (
            'id' => self::$summit->getId(),
            'filter' => ['duration>0', 'duration<=60','speakers_count>1']
        );

        $headers = array
        (
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        );

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $events = json_decode($content);
        $this->assertTrue(!is_null($events));
    }

    public function testImportEventData(){
        $this->markTestSkipped('Skipped test: needs review');

        /*        $csv_content = <<<CSV
        title,abstract,type,track,social_summary,allow_feedback,to_record,tags,speakers_names,speakers,start_date,end_date,is_published,selection_plan,attendees_expected_learnt,problem_addressed,location
        test1,test abstract1,TEST PRESENTATION TYPE,DEFAULT TRACK,social test1,1,1,tag1|tag2|tag3,Sebas Marcet|Sebas 1 Marcet|Sebas 2 Marcet,smarcet@gmail.com|smarcet+1@gmail.com,smarcet+2@gmail.com,2020-01-01 13:00:00,2020-01-01 13:45:00,1,TEST_SELECTION_PLAN,DEFAULT TRACK,big things,world issues,TEST VENUE
        test2,test abstract2,TEST PRESENTATION TYPE,DEFAULT TRACK,social test2,1,1,tag1|tag2,Sebas  Marcet,smarcet@gmail.com,2020-01-01 13:45:00,2020-01-01 14:45:00,1,TEST_SELECTION_PLAN,big things,world issues,TEST VENUE
        test3,test abstract3,TEST PRESENTATION TYPE,DEFAULT TRACK,social test3,1,1,tag4,Sebas 2 Marcet,smarcet+2@gmail.com,2020-01-01 14:45:00,2020-01-01 15:45:00,1,TEST_SELECTION_PLAN,big things,world issues,
        CSV;*/
        $csv_content = <<<CSV
track,start_date,end_date,type,title,abstract,attendees_expected_learnt,social_summary ,speakers_names,speakers,selection_plan
Security,2020-11-12 8:00:00,2020-11-12 9:00:00,Presentation,Security Projects Alignment,"OCP-Security scope / threat model
Compare Resiliency approaches
General role of RoT
Alignment on security requirements across OCP Server sub-groups.",Cross-orgs alignment/sync on scope and approaches ,,JP Mon,jp@tipit.net,Draft Presentations Submissions
CSV;

        $path = "/tmp/events.csv";

        file_put_contents($path, $csv_content);

        $file = new UploadedFile($path, "events.csv", 'text/csv', null, true);

        $params = [
            'summit_id' => self::$summit->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitEventsApiController@importEventData",
            $params,
            [
                'send_speaker_email' => true,
            ],
            [],
            [
                'file' => $file,
            ],
            $headers
        );

        $this->assertResponseStatus(200);
    }

    public function testGetOverflowPublishedEvents()
    {
        $start_date = clone(self::$summit->getBeginDate());
        $end_date = clone($start_date);
        $end_date = $end_date->add(new \DateInterval("PT1H"));

        $overflow_event = new SummitEvent();
        $overflow_event->setTitle(sprintf("Overflow Event %s", str_random(16)));
        $overflow_event->setAbstract(sprintf("Overflow Event Abstract %s", str_random(16)));
        $overflow_event->setCategory(self::$defaultTrack);
        $overflow_event->setType(self::$defaultEventType);
        self::$summit->addEvent($overflow_event);
        $overflow_event->setStartDate($start_date);
        $overflow_event->setEndDate($end_date);
        $overflow_event->publish();
        $overflow_event->setOverflow("https://testoverflow.org", true);

        // same summit, overflow occupancy, but NOT published -> must be excluded by the published filter
        $unpublished_overflow_event = new SummitEvent();
        $unpublished_overflow_event->setTitle(sprintf("Unpublished Overflow Event %s", str_random(16)));
        $unpublished_overflow_event->setAbstract(sprintf("Unpublished Overflow Event Abstract %s", str_random(16)));
        $unpublished_overflow_event->setCategory(self::$defaultTrack);
        $unpublished_overflow_event->setType(self::$defaultEventType);
        self::$summit->addEvent($unpublished_overflow_event);
        $unpublished_overflow_event->setStartDate($start_date);
        $unpublished_overflow_event->setEndDate($end_date);
        $unpublished_overflow_event->setOverflow("https://testoverflow-unpublished.org", true);

        // different summit, published, overflow occupancy -> must be excluded by the summit_id filter
        $other_summit_start_date = clone(self::$summit2->getBeginDate());
        $other_summit_end_date = clone($other_summit_start_date);
        $other_summit_end_date = $other_summit_end_date->add(new \DateInterval("PT1H"));

        $other_summit_overflow_event = new SummitEvent();
        $other_summit_overflow_event->setTitle(sprintf("Other Summit Overflow Event %s", str_random(16)));
        $other_summit_overflow_event->setAbstract(sprintf("Other Summit Overflow Event Abstract %s", str_random(16)));
        $other_summit_overflow_event->setCategory(self::$defaultTrack);
        $other_summit_overflow_event->setType(self::$defaultEventType);
        self::$summit2->addEvent($other_summit_overflow_event);
        $other_summit_overflow_event->setStartDate($other_summit_start_date);
        $other_summit_overflow_event->setEndDate($other_summit_end_date);
        $other_summit_overflow_event->publish();
        $other_summit_overflow_event->setOverflow("https://testoverflow-othersummit.org", true);

        self::$em->persist($overflow_event);
        self::$em->persist($unpublished_overflow_event);
        self::$em->persist($other_summit_overflow_event);
        self::$em->flush();

        $params = [
            'id' => self::$summit->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE" => "application/json"
        ];

        $response = $this->action
        (
            "GET",
            "OAuth2SummitEventsApiController@getOverflowPublishedEvents",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $this->assertResponseStatus(200);

        $result = json_decode($response->getContent(), true);
        $this->assertNotNull($result);
        $this->assertEquals(1, $result['total']);
        $this->assertEquals($overflow_event->getId(), $result['data'][0]['id']);
    }

    private function createPublishedEventForOverflow(): SummitEvent
    {
        $start_date = clone(self::$summit->getBeginDate());
        $end_date = (clone $start_date)->add(new \DateInterval("PT1H"));

        $event = new SummitEvent();
        $event->setTitle(sprintf("Overflow Key Event %s", str_random(16)));
        $event->setAbstract(sprintf("Overflow Key Event Abstract %s", str_random(16)));
        $event->setCategory(self::$defaultTrack);
        $event->setType(self::$defaultEventType);
        self::$summit->addEvent($event);
        $event->setStartDate($start_date);
        $event->setEndDate($end_date);
        $event->publish();
        self::$em->persist($event);
        self::$em->flush();
        return $event;
    }

    private function putOverflow(SummitEvent $event, string $streaming_url, bool $is_secure = false)
    {
        return $this->action
        (
            "PUT",
            "OAuth2SummitEventsApiController@setOverflow",
            ['id' => self::$summit->getId(), 'event_id' => $event->getId()],
            [], [], [],
            ["HTTP_Authorization" => " Bearer " . $this->access_token, "CONTENT_TYPE" => "application/json"],
            json_encode([
                'overflow_streaming_url' => $streaming_url,
                'overflow_stream_is_secure' => $is_secure,
            ])
        );
    }

    private function deleteOverflow(SummitEvent $event)
    {
        return $this->action
        (
            "DELETE",
            "OAuth2SummitEventsApiController@clearOverflow",
            ['id' => self::$summit->getId(), 'event_id' => $event->getId()],
            [], [], [],
            ["HTTP_Authorization" => " Bearer " . $this->access_token, "CONTENT_TYPE" => "application/json"],
            json_encode([])
        );
    }

    private function assertOverflowLifeCycleDispatched(string $expected_key): void
    {
        Queue::assertPushed(ProcessScheduleEntityLifeCycleEvent::class, function ($job) use ($expected_key) {
            return $job->entity_type == Presentation::PresentationOverflowEntityType
                && str_contains($job->params['overflow_url'], 'k=' . $expected_key);
        });
    }

    public function testSetOverflowTwiceKeepsStreamKey()
    {
        Queue::fake();
        $event = $this->createPublishedEventForOverflow();

        $response = $this->putOverflow($event, "https://testoverflow-first.org", true);
        $this->assertResponseStatus(201);
        $first = json_decode($response->getContent(), true);
        $first_key = $first['overflow_stream_key'];
        $this->assertNotEmpty($first_key);
        $this->assertOverflowLifeCycleDispatched($first_key);

        $response = $this->putOverflow($event, "https://testoverflow-second.org", false);
        $this->assertResponseStatus(201);
        $second = json_decode($response->getContent(), true);

        $this->assertEquals($first_key, $second['overflow_stream_key']);
        $this->assertEquals("https://testoverflow-second.org", $second['overflow_streaming_url']);
        $this->assertOverflowLifeCycleDispatched($second['overflow_stream_key']);
        // one PresentationOverflow lifecycle job per PUT (other entity types may be pushed by event setup)
        $this->assertCount(2, Queue::pushed(ProcessScheduleEntityLifeCycleEvent::class, function ($job) {
            return $job->entity_type == Presentation::PresentationOverflowEntityType;
        }));

        self::$em->clear();
        $found = self::$em->getRepository(SummitEvent::class)
            ->getBySummitAndOverflowStreamKey(self::$summit, $first_key);
        $this->assertNotNull($found);
        $this->assertEquals($event->getId(), $found->getId());
    }

    public function testSetClearSetOverflowGeneratesNewStreamKey()
    {
        Queue::fake();
        $event = $this->createPublishedEventForOverflow();

        $response = $this->putOverflow($event, "https://testoverflow-first.org");
        $this->assertResponseStatus(201);
        $first_key = json_decode($response->getContent(), true)['overflow_stream_key'];
        $this->assertNotEmpty($first_key);

        $this->deleteOverflow($event);
        $this->assertResponseStatus(201);

        $response = $this->putOverflow($event, "https://testoverflow-first.org");
        $this->assertResponseStatus(201);
        $new_key = json_decode($response->getContent(), true)['overflow_stream_key'];

        $this->assertNotEmpty($new_key);
        $this->assertNotEquals($first_key, $new_key);
        $this->assertOverflowLifeCycleDispatched($new_key);
    }

    public function testSetOverflowGeneratesKeyWhenOnOverflowWithoutKey()
    {
        Queue::fake();
        $event = $this->createPublishedEventForOverflow();
        // reachable state: occupancy OVERFLOW but no key (key is only nulled by clearOverflow)
        $event->setOverflow("https://testoverflow-nokey.org", false);
        $this->assertNull($event->getOverflowStreamKey());
        self::$em->persist($event);
        self::$em->flush();

        $response = $this->putOverflow($event, "https://testoverflow-nokey-updated.org");
        $this->assertResponseStatus(201);
        $key = json_decode($response->getContent(), true)['overflow_stream_key'];

        $this->assertNotEmpty($key);
        $this->assertOverflowLifeCycleDispatched($key);
    }

    public function testSetOverflowAfterOccupancyStepDownGeneratesNewStreamKey()
    {
        Queue::fake();
        $event = $this->createPublishedEventForOverflow();

        $response = $this->putOverflow($event, "https://testoverflow-first.org");
        $this->assertResponseStatus(201);
        $first_key = json_decode($response->getContent(), true)['overflow_stream_key'];
        $this->assertNotEmpty($first_key);

        // step occupancy down through the generic event update (room occupancy "-" button),
        // which does not clear the overflow key
        $response = $this->action
        (
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            ['id' => self::$summit->getId(), 'event_id' => $event->getId()],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode(['occupancy' => SummitEvent::OccupancyFull])
        );
        $this->assertResponseStatus(200);
        $updated = json_decode($response->getContent(), true);
        $this->assertEquals(SummitEvent::OccupancyFull, $updated['occupancy']);
        $this->assertEquals($first_key, $updated['overflow_stream_key']);

        $response = $this->putOverflow($event, "https://testoverflow-second.org");
        $this->assertResponseStatus(201);
        $new_key = json_decode($response->getContent(), true)['overflow_stream_key'];

        $this->assertNotEmpty($new_key);
        $this->assertNotEquals($first_key, $new_key);
        $this->assertOverflowLifeCycleDispatched($new_key);

        self::$em->clear();
        $repository = self::$em->getRepository(SummitEvent::class);
        $this->assertNull($repository->getBySummitAndOverflowStreamKey(self::$summit, $first_key));
        $found = $repository->getBySummitAndOverflowStreamKey(self::$summit, $new_key);
        $this->assertNotNull($found);
        $this->assertEquals($event->getId(), $found->getId());
    }

    public function testUpdateUnpublishedEventClearsPublishingDates()
    {
        $start_date = clone(self::$summit->getBeginDate());
        $end_date = (clone $start_date)->add(new \DateInterval("PT1H"));

        $event = new SummitEvent();
        $event->setTitle(sprintf("Clear Dates API Event %s", str_random(16)));
        $event->setAbstract("Clear dates test abstract");
        $event->setCategory(self::$defaultTrack);
        $event->setType(self::$defaultEventType);
        $event->setLocation(self::$mainVenue);
        self::$summit->addEvent($event);
        $event->setStartDate($start_date);
        $event->setEndDate($end_date);
        self::$em->persist($event);
        self::$em->flush();

        $expected_duration = $event->getDuration();
        $this->assertGreaterThan(0, $expected_duration);

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            ['id' => self::$summit->getId(), 'event_id' => $event->getId()],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'start_date' => null,
                'end_date' => null,
            ])
        );

        $this->assertResponseStatus(200);
        $updated = json_decode($response->getContent(), true);
        $this->assertNull($updated['start_date']);
        $this->assertNull($updated['end_date']);
        $this->assertEquals(self::$mainVenue->getId(), $updated['location_id']);
        $this->assertEquals($expected_duration, $updated['duration']);
    }

    public function testUpdatePublishedEventRejectsClearingPublishingDates()
    {
        $event = $this->createPublishedEventForOverflow();
        $event_id = $event->getId();
        $original_start = $event->getStartDate()->getTimestamp();
        $original_end = $event->getEndDate()->getTimestamp();

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            ['id' => self::$summit->getId(), 'event_id' => $event_id],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'start_date' => null,
                'end_date' => null,
            ])
        );

        $this->assertResponseStatus(412);
        $this->assertStringContainsString('Unpublish it first', $response->getContent());

        self::$em->clear();
        $reFetched = self::$em->find(SummitEvent::class, $event_id);
        $this->assertNotNull($reFetched);
        $this->assertTrue($reFetched->isPublished());
        $this->assertNotNull($reFetched->getStartDate());
        $this->assertNotNull($reFetched->getEndDate());
        $this->assertEquals($original_start, $reFetched->getStartDate()->getTimestamp());
        $this->assertEquals($original_end, $reFetched->getEndDate()->getTimestamp());
    }

    public function testUpdateEventRejectsSingleNonNullDateWithNullPeer()
    {
        $start_date = clone(self::$summit->getBeginDate());
        $end_date = (clone $start_date)->add(new \DateInterval("PT1H"));

        $event = new SummitEvent();
        $event->setTitle(sprintf("Half Null Dates API Event %s", str_random(16)));
        $event->setAbstract("Half null dates test abstract");
        $event->setCategory(self::$defaultTrack);
        $event->setType(self::$defaultEventType);
        self::$summit->addEvent($event);
        $event->setStartDate($start_date);
        $event->setEndDate($end_date);
        self::$em->persist($event);
        self::$em->flush();

        $event_id = $event->getId();
        $original_start = $event->getStartDate()->getTimestamp();
        $original_end = $event->getEndDate()->getTimestamp();

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            ['id' => self::$summit->getId(), 'event_id' => $event_id],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'start_date' => $start_date->getTimestamp(),
                'end_date' => null,
            ])
        );
        $this->assertResponseStatus(412);
        $this->assertStringContainsString('end date', strtolower($response->getContent()));

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            ['id' => self::$summit->getId(), 'event_id' => $event_id],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'start_date' => null,
                'end_date' => $end_date->getTimestamp(),
            ])
        );
        $this->assertResponseStatus(412);
        $this->assertNotEmpty($response->getContent());

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            ['id' => self::$summit->getId(), 'event_id' => $event_id],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'start_date' => null,
            ])
        );
        $this->assertResponseStatus(412);
        $this->assertStringContainsString(
            'Both start_date and end_date must be set to null to clear publishing dates.',
            $response->getContent()
        );

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            ['id' => self::$summit->getId(), 'event_id' => $event_id],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'end_date' => null,
            ])
        );
        $this->assertResponseStatus(412);
        $this->assertStringContainsString(
            'Both start_date and end_date must be set to null to clear publishing dates.',
            $response->getContent()
        );

        // Single non-null start_date without end_date stays backward-compatible (200 no-op).
        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateEvent",
            ['id' => self::$summit->getId(), 'event_id' => $event_id],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'start_date' => $start_date->getTimestamp(),
            ])
        );
        $this->assertResponseStatus(200);

        self::$em->clear();
        $reFetched = self::$em->find(SummitEvent::class, $event_id);
        $this->assertNotNull($reFetched->getStartDate());
        $this->assertNotNull($reFetched->getEndDate());
        $this->assertEquals($original_start, $reFetched->getStartDate()->getTimestamp());
        $this->assertEquals($original_end, $reFetched->getEndDate()->getTimestamp());
    }

    public function testUpdateDraftEventClearsPublishingDates()
    {
        $start_date = clone(self::$summit->getBeginDate());
        $end_date = (clone $start_date)->add(new \DateInterval("PT1H"));

        $presentation = new Presentation();
        self::$summit->addEvent($presentation);
        $presentation->setTitle(sprintf("Draft Clear Dates Presentation %s", str_random(16)));
        $presentation->setAbstract("Draft clear dates abstract");
        $presentation->setCategory(self::$defaultTrack);
        $presentation->setType(self::$defaultPresentationType);
        $presentation->setLocation(self::$mainVenue);
        $presentation->setProgress(Presentation::PHASE_SUMMARY);
        $presentation->setStartDate($start_date);
        $presentation->setEndDate($end_date);
        self::$em->persist($presentation);
        self::$em->flush();

        $presentation_id = $presentation->getId();
        $expected_duration = $presentation->getDuration();
        $this->assertGreaterThan(0, $expected_duration);

        $response = $this->action(
            "PUT",
            "OAuth2SummitEventsApiController@updateDraftEvent",
            ['id' => self::$summit->getId(), 'event_id' => $presentation_id],
            [], [], [],
            $this->getAuthHeaders(),
            json_encode([
                'start_date' => null,
                'end_date' => null,
            ])
        );

        $this->assertResponseStatus(200);
        $updated = json_decode($response->getContent(), true);
        $this->assertNull($updated['start_date']);
        $this->assertNull($updated['end_date']);
        $this->assertEquals(self::$mainVenue->getId(), $updated['location_id']);
        $this->assertEquals($expected_duration, $updated['duration']);
        $this->assertNotEquals(Presentation::PHASE_COMPLETE, $updated['progress']);

        self::$em->clear();
        $reFetched = self::$em->find(Presentation::class, $presentation_id);
        $this->assertNotNull($reFetched);
        $this->assertNull($reFetched->getStartDate());
        $this->assertNull($reFetched->getEndDate());
        $this->assertEquals(self::$mainVenue->getId(), $reFetched->getLocationId());
        $this->assertEquals($expected_duration, $reFetched->getDuration());
    }
}
