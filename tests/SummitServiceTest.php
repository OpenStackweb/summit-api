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

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use models\summit\ISummitEventType;
use models\summit\SummitEvent;
use models\summit\SummitEventType;
use App\Models\Foundation\Summit\Events\SummitEventTypeConstants;
use services\model\ISummitService;
use App\Jobs\CopyClonedMediaUploadFilesJob;
use App\Models\Utils\IStorageTypesConstants;
use App\Services\Utils\ILockManagerService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use LaravelDoctrine\ORM\Facades\Registry;
use models\summit\PendingMediaUpload;
use models\summit\Presentation;
use models\summit\PresentationMediaUpload;
use models\summit\SummitMediaFileType;
use models\summit\SummitMediaUploadType;
use models\utils\SilverstripeBaseModel;
use services\model\SummitService;

/**
 * Class SummitServiceTest
 */
final class SummitServiceTest extends BrowserKitTestCase
{
    use InsertSummitTestData;
    use InsertMemberTestData;

    protected function setUp(): void
    {
        parent::setUp();
        self::insertMemberTestData(\App\Models\Foundation\Main\IGroup::SuperAdmins);
        self::$defaultMember = self::$member;
        self::insertSummitTestData();

        // SummitService::saveOrUpdateEvent()/publishEvent() read the current user via the
        // \App\Facades\ResourceServerContext static facade to stamp created_by/updated_by.
        // The concrete \models\oauth2\ResourceServerContext is final, so Mockery can't mock
        // the facade directly - mock the interface instead and rebind it under the facade's
        // accessor key (established this session in tests/PresentationServiceTest.php).
        $resource_server_context_mock = \Mockery::mock(\models\oauth2\IResourceServerContext::class);
        $resource_server_context_mock->shouldReceive('getCurrentUser')->with(false)->andReturn(self::$defaultMember);
        App::instance('resource_server_context', $resource_server_context_mock);
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        self::clearMemberTestData();
        parent::tearDown();
        \Mockery::close();
    }

    /**
     * self::$defaultEventType has blackout_times='All' (a deliberate InsertSummitTestData
     * fixture choice meant to conflict with everything else), and a pre-seeded event of that
     * type already occupies most of the summit's first day - unusable for tests that need to
     * create their OWN non-conflicting events. Build a dedicated, non-blackout event type.
     */
    private function createNonBlackoutEventType(): SummitEventType
    {
        $type = new SummitEventType();
        $type->setType(ISummitEventType::Lunch);
        $type->setBlackoutTimes(SummitEventTypeConstants::BLACKOUT_TIME_NONE);
        self::$summit->addEventType($type);
        self::$em->persist($type);
        self::$em->flush();
        return $type;
    }

    /**
     * @return \DateTime[] [$start_date, $end_date], both within the summit's date range.
     */
    private function nonConflictingEventWindow(): array
    {
        $start_date = (clone self::$summit->getBeginDate())->add(new \DateInterval('PT1H'));
        $end_date = (clone $start_date)->add(new \DateInterval('PT1H'));
        return [$start_date, $end_date];
    }

    /**
     * SummitService::processRegistrationCompaniesData() (SummitService.php:3586) wraps each
     * CSV row's tx_service->transaction() call in a LOCAL try/catch (:3608-3646), outside the
     * transaction's own closure - the same log-and-skip shape SummitOrderService::processTicketData()
     * now also uses. Prove one bad row (a company already attached to the summit, triggering
     * addCompany()'s ValidationException at SummitService.php:3334) does NOT stop a later, valid
     * row from being processed.
     */
    public function testProcessRegistrationCompaniesDataSkipsFailingRowButProcessesLaterRows()
    {
        Storage::fake('s3');

        $service = App::make(ISummitService::class);
        $summit_id = self::$summit->getId();

        // pre-attach an existing company to the summit so the CSV row for it
        // triggers addCompany()'s "already has a company" ValidationException
        $existing_company = self::$companies[0];
        $service->addCompany($summit_id, $existing_company->getId());

        $new_company_name = 'New Row Company ' . uniqid();

        $csv_content = <<<CSV
name,
{$existing_company->getName()},
{$new_company_name},
CSV;

        $filename = 'registration_companies_isolation_test.csv';
        Storage::disk('s3')->put("tmp/registration_companies_import/{$filename}", $csv_content);

        // processRegistrationCompaniesData() catches each row's transaction failure
        // locally, so it returns normally even though the first row fails.
        $service->processRegistrationCompaniesData($summit_id, $filename);

        self::$em->clear();
        self::$summit = self::$summit_repository->find($summit_id);

        $new_company_on_summit = self::$summit->getRegistrationCompanyByName($new_company_name);
        $this->assertNotNull($new_company_on_summit);
    }

    /**
     * SummitService::unPublishEvents() (SummitService.php:1467) loops calling
     * unPublishEvent() (:1034, its own nested transaction) per event id - no try/catch.
     * The FIRST (valid) id's unpublish commits inside its own nested transaction; a SECOND,
     * nonexistent id then throws EntityNotFoundException (:1041), rolling back the ENTIRE
     * batch, including the first id's already-committed unpublish.
     */
    public function testUnPublishEventsRollsBackAlreadyCommittedUnpublishOnLaterBadEventId()
    {
        $service = App::make(ISummitService::class);
        $event_type = $this->createNonBlackoutEventType();
        [$start_date, $end_date] = $this->nonConflictingEventWindow();

        // No location_id set - AbstractPublishService::validateBlackOutTimesAndTimes()
        // only enforces blackout collisions when the event has a non-null location
        // (Summit fixture data seeds many published events spanning the whole date
        // range with blackout_times set, so any located event anywhere would collide).
        $event = $service->addEvent(self::$summit, [
            'title' => 'Batch Unpublish Test ' . uniqid(),
            'type_id' => $event_type->getId(),
            'start_date' => $start_date->getTimestamp(),
            'end_date' => $end_date->getTimestamp(),
        ]);
        $event_id = $event->getId();
        $service->publishEvent(self::$summit, $event_id, []);

        try {
            $service->unPublishEvents(self::$summit, ['events' => [$event_id, 999999999]]);
            $this->fail('Expected EntityNotFoundException was not thrown');
        } catch (EntityNotFoundException $ex) {
            $this->assertStringContainsString('999999999', $ex->getMessage());
        }

        self::$em->clear();
        $reFetched = self::$em->find(SummitEvent::class, $event_id);
        $this->assertNotNull($reFetched);
        $this->assertTrue($reFetched->isPublished());
    }

    /**
     * SummitService::updateAndPublishEvents() (SummitService.php:1488) loops calling
     * updateEvent() (:620, own nested transaction) then publishEvent() (:966, own nested
     * transaction) per event - no try/catch. Item 1's update+publish commits fully; item 2's
     * bad location_id then rolls back the whole call - including item 1's already-committed
     * update+publish.
     *
     * The exception is thrown by updateEvent()'s underlying saveOrUpdateEvent()
     * (SummitService.php:702-708, "location id %s does not exists!") - NOT by publishEvent()'s
     * own, textually-identical location check (:999-1008). Since updateAndPublishEvents()
     * passes the SAME $event_data to both calls and calls updateEvent() first (:1495-1496),
     * saveOrUpdateEvent()'s unconditional (no isAllowsLocation gate) location-existence check
     * always preempts publishEvent()'s gated one for any bad location_id in that payload -
     * confirmed via code review during spec-verify; publishEvent()'s own check is not reachable
     * through this call site. This still proves the pair's core claim (a batch item's nested-tx
     * failure rolls back an EARLIER item's already-committed nested-tx work), just via
     * updateEvent()'s nested transaction rather than publishEvent()'s specifically.
     */
    public function testUpdateAndPublishEventsRollsBackAlreadyCommittedFirstItemWhenSecondItemsUpdateEventFailsOnBadLocationId()
    {
        $service = App::make(ISummitService::class);
        $event_type = $this->createNonBlackoutEventType();
        [$start_date, $end_date] = $this->nonConflictingEventWindow();

        // event1 has no location_id - it gets published within the batch call, and
        // AbstractPublishService::validateBlackOutTimesAndTimes() only enforces blackout
        // collisions when the event has a non-null location (see the sibling test above).
        $original_title_1 = 'Original Title 1 ' . uniqid();
        $event1 = $service->addEvent(self::$summit, [
            'title' => $original_title_1,
            'type_id' => $event_type->getId(),
            'start_date' => $start_date->getTimestamp(),
            'end_date' => $end_date->getTimestamp(),
        ]);
        $event1_id = $event1->getId();

        $event2 = $service->addEvent(self::$summit, [
            'title' => 'Event 2 ' . uniqid(),
            'type_id' => $event_type->getId(),
            'location_id' => self::$mainVenue->getId(),
            'start_date' => $start_date->getTimestamp(),
            'end_date' => $end_date->getTimestamp(),
        ]);
        $event2_id = $event2->getId();

        try {
            $service->updateAndPublishEvents(self::$summit, [
                'events' => [
                    [
                        'id' => $event1_id,
                        'title' => 'Updated Title Should Not Persist',
                        'start_date' => $start_date->getTimestamp(),
                        'end_date' => $end_date->getTimestamp(),
                    ],
                    [
                        'id' => $event2_id,
                        'start_date' => $start_date->getTimestamp(),
                        'end_date' => $end_date->getTimestamp(),
                        'location_id' => 999999999,
                    ],
                ],
            ]);
            $this->fail('Expected EntityNotFoundException was not thrown');
        } catch (EntityNotFoundException $ex) {
            $this->assertStringContainsString('location id', $ex->getMessage());
        }

        self::$em->clear();
        $reFetchedEvent1 = self::$em->find(SummitEvent::class, $event1_id);
        $this->assertNotNull($reFetchedEvent1);
        $this->assertEquals($original_title_1, $reFetchedEvent1->getTitle());
        $this->assertFalse($reFetchedEvent1->isPublished());
    }

    /**
     * Volume happy path for processEventData(): every row of a 20-row CSV is valid
     * (existing event type + track, title, description), so all 20 events must exist
     * afterwards and the source file must be deleted.
     */
    public function testProcessEventDataImportsAllRowsWhenEveryRowIsValid()
    {
        Storage::fake('s3');

        $service = App::make(ISummitService::class);
        $summit_id = self::$summit->getId();
        $type_name = self::$defaultEventType->getType();
        $track_title = self::$defaultTrack->getTitle();

        $uid = uniqid();
        $titles = [];
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $title = sprintf('CSV Bulk Event %02d %s', $i, $uid);
            $titles[] = $title;
            $rows[] = sprintf('%s,%s,%s,Bulk import row %02d', $type_name, $track_title, $title, $i);
        }
        $csv_content = "type,track,title,description\n" . implode("\n", $rows);

        $filename = 'events_all_valid.csv';
        $path = "tmp/events_imports/{$filename}";
        Storage::disk('s3')->put($path, $csv_content);

        $service->processEventData($summit_id, $filename, false);

        self::$em->clear();

        foreach ($titles as $title) {
            $event = self::$em->getRepository(SummitEvent::class)->findOneBy(['title' => $title]);
            $this->assertNotNull($event, sprintf('Event "%s" should have been imported', $title));
            $this->assertEquals($summit_id, $event->getSummitId());
        }
        $this->assertFalse(
            Storage::disk('s3')->exists($path),
            'A fully-processed import must delete its source file'
        );
    }

    /**
     * Volume mixed outcome for processEventData(): 20 rows where 15 carry a
     * nonexistent event type (the row transaction throws EntityNotFoundException,
     * the per-row catch logs and skips) interleaved with 5 valid rows. The 5 valid
     * events must import, the 15 failing rows must leave nothing behind, the import
     * must not throw, and the file is still deleted.
     */
    public function testProcessEventDataImportsOnlyValidRowsWhenMostRowsFail()
    {
        Storage::fake('s3');

        $service = App::make(ISummitService::class);
        $summit_id = self::$summit->getId();
        $type_name = self::$defaultEventType->getType();
        $track_title = self::$defaultTrack->getTitle();

        $uid = uniqid();
        $good_titles = [];
        $bad_titles = [];
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            // every 4th row is valid: failures happen before and after each success
            $is_good = ($i % 4 === 0);
            $title = sprintf('CSV Mixed Event %02d %s', $i, $uid);
            if ($is_good) $good_titles[] = $title; else $bad_titles[] = $title;
            $rows[] = sprintf(
                '%s,%s,%s,Mixed import row %02d',
                $is_good ? $type_name : 'NON EXISTENT EVENT TYPE',
                $track_title,
                $title,
                $i
            );
        }
        $csv_content = "type,track,title,description\n" . implode("\n", $rows);

        $filename = 'events_mixed.csv';
        $path = "tmp/events_imports/{$filename}";
        Storage::disk('s3')->put($path, $csv_content);

        // must not throw: failing rows are logged and skipped
        $service->processEventData($summit_id, $filename, false);

        self::$em->clear();

        $this->assertCount(5, $good_titles);
        $this->assertCount(15, $bad_titles);
        foreach ($good_titles as $title) {
            $this->assertNotNull(
                self::$em->getRepository(SummitEvent::class)->findOneBy(['title' => $title]),
                sprintf('Valid row event "%s" should have been imported', $title)
            );
        }
        foreach ($bad_titles as $title) {
            $this->assertNull(
                self::$em->getRepository(SummitEvent::class)->findOneBy(['title' => $title]),
                sprintf('Failing row event "%s" should not exist', $title)
            );
        }
        $this->assertFalse(
            Storage::disk('s3')->exists($path),
            'Known per-row failures must not block the source file deletion'
        );
    }

    public function testUpdateEventClearsPublishingDatesOnUnpublishedEventPreservingLocationAndDuration()
    {
        $service = App::make(ISummitService::class);
        $event_type = $this->createNonBlackoutEventType();
        [$start_date, $end_date] = $this->nonConflictingEventWindow();
        $location_id = self::$mainVenue->getId();

        $event = $service->addEvent(self::$summit, [
            'title' => 'Clear Dates Unpublished Test ' . uniqid(),
            'type_id' => $event_type->getId(),
            'location_id' => $location_id,
            'start_date' => $start_date->getTimestamp(),
            'end_date' => $end_date->getTimestamp(),
        ]);
        $event_id = $event->getId();
        $expected_duration = $event->getDuration();

        $this->assertNotNull($event->getStartDate());
        $this->assertNotNull($event->getEndDate());
        $this->assertGreaterThan(0, $expected_duration);

        $service->updateEvent(self::$summit, $event_id, [
            'start_date' => null,
            'end_date' => null,
        ]);

        self::$em->clear();
        $reFetched = self::$em->find(SummitEvent::class, $event_id);
        $this->assertNotNull($reFetched);
        $this->assertFalse($reFetched->isPublished());
        $this->assertNull($reFetched->getStartDate());
        $this->assertNull($reFetched->getEndDate());
        $this->assertEquals($location_id, $reFetched->getLocationId());
        $this->assertEquals($expected_duration, $reFetched->getDuration());
    }

    public function testUpdateEventRejectsClearingPublishingDatesOnPublishedEvent()
    {
        $service = App::make(ISummitService::class);
        $event_type = $this->createNonBlackoutEventType();
        [$start_date, $end_date] = $this->nonConflictingEventWindow();

        $event = $service->addEvent(self::$summit, [
            'title' => 'Clear Dates Published Test ' . uniqid(),
            'type_id' => $event_type->getId(),
            'start_date' => $start_date->getTimestamp(),
            'end_date' => $end_date->getTimestamp(),
        ]);
        $event_id = $event->getId();
        $service->publishEvent(self::$summit, $event_id, []);

        try {
            $service->updateEvent(self::$summit, $event_id, [
                'start_date' => null,
                'end_date' => null,
            ]);
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('Unpublish it first', $ex->getMessage());
        }

        self::$em->clear();
        $reFetched = self::$em->find(SummitEvent::class, $event_id);
        $this->assertNotNull($reFetched);
        $this->assertTrue($reFetched->isPublished());
        $this->assertNotNull($reFetched->getStartDate());
        $this->assertNotNull($reFetched->getEndDate());
    }

    public function testUpdateEventRejectsHalfNullPublishingDates()
    {
        $service = App::make(ISummitService::class);
        $event_type = $this->createNonBlackoutEventType();
        [$start_date, $end_date] = $this->nonConflictingEventWindow();

        $event = $service->addEvent(self::$summit, [
            'title' => 'Half Null Dates Test ' . uniqid(),
            'type_id' => $event_type->getId(),
            'start_date' => $start_date->getTimestamp(),
            'end_date' => $end_date->getTimestamp(),
        ]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Both start_date and end_date must be set to null to clear publishing dates.');
        $service->updateEvent(self::$summit, $event->getId(), [
            'start_date' => $start_date->getTimestamp(),
            'end_date' => null,
        ]);
    }

    public function testUpdateEventRejectsSingleNullPublishingDateKey()
    {
        $service = App::make(ISummitService::class);
        $event_type = $this->createNonBlackoutEventType();
        [$start_date, $end_date] = $this->nonConflictingEventWindow();

        $event = $service->addEvent(self::$summit, [
            'title' => 'Single Null Date Key Test ' . uniqid(),
            'type_id' => $event_type->getId(),
            'start_date' => $start_date->getTimestamp(),
            'end_date' => $end_date->getTimestamp(),
        ]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Both start_date and end_date must be set to null to clear publishing dates.');
        $service->updateEvent(self::$summit, $event->getId(), [
            'start_date' => null,
        ]);
    }

    public function testSingleNonNullPublishingDateRemainsBackwardCompatible()
    {
        $service = App::make(ISummitService::class);
        $event_type = $this->createNonBlackoutEventType();
        [$start_date, $end_date] = $this->nonConflictingEventWindow();

        $created = $service->addEvent(self::$summit, [
            'title' => 'Single Non Null Date Add Test ' . uniqid(),
            'type_id' => $event_type->getId(),
            'start_date' => $start_date->getTimestamp(),
        ]);
        $this->assertNull($created->getStartDate());
        $this->assertNull($created->getEndDate());

        $scheduled = $service->addEvent(self::$summit, [
            'title' => 'Single Non Null Date Update Test ' . uniqid(),
            'type_id' => $event_type->getId(),
            'start_date' => $start_date->getTimestamp(),
            'end_date' => $end_date->getTimestamp(),
        ]);
        $original_start = $scheduled->getStartDate()->getTimestamp();
        $original_end = $scheduled->getEndDate()->getTimestamp();

        $service->updateEvent(self::$summit, $scheduled->getId(), [
            'start_date' => $start_date->getTimestamp(),
        ]);

        self::$em->clear();
        $reFetched = self::$em->find(SummitEvent::class, $scheduled->getId());
        $this->assertNotNull($reFetched->getStartDate());
        $this->assertNotNull($reFetched->getEndDate());
        $this->assertEquals($original_start, $reFetched->getStartDate()->getTimestamp());
        $this->assertEquals($original_end, $reFetched->getEndDate()->getTimestamp());
    }

    public function testProcessPendingMediaUploadsSkipsUploadWhileCloneCopyHoldsItsLock(): void
    {
        $presentation = self::$summit->getPresentations()[0];
        $upload = $presentation->getMediaUploads()->first();

        $pending = new PendingMediaUpload();
        $pending->setSummitId(self::$summit->getId());
        $pending->setMediaUploadTypeId($upload->getMediaUploadType()->getId());
        $pending->setMediaUpload($upload);
        $pending->setPublicPath($upload->getPath(IStorageTypesConstants::PublicType));
        $pending->setPrivatePath($upload->getPath(IStorageTypesConstants::PrivateType));
        $pending->setFileName($upload->getFilename());
        $pending->setTempFilePath('upload/does-not-exist/' . $upload->getFilename());
        $pending->setStatus(PendingMediaUpload::STATUS_PENDING);
        self::$em->persist($pending);
        self::$em->flush();
        $pending_id = $pending->getId();

        $reload = function () use ($pending_id): PendingMediaUpload {
            $em = Registry::getManager(SilverstripeBaseModel::EntityManager);
            $em->clear();
            return $em->find(PendingMediaUpload::class, $pending_id);
        };

        $locks = App::make(ILockManagerService::class);
        $name = SummitService::mediaUploadStorageLockName($presentation->getId(), $upload->getFilename());
        $token = $locks->acquireLock($name, 60);
        try {
            App::make(ISummitService::class)->processPendingMediaUploads();
        } finally {
            $locks->releaseLock($name, $token);
        }

        $row = $reload();
        $this->assertSame(PendingMediaUpload::STATUS_PENDING, $row->getStatus());
        $this->assertSame(0, $row->getAttempts());

        // control: with the lock free the same row IS attempted (its temp file does not exist,
        // so the attempt fails and is counted), which proves the lock is what skipped it above
        App::make(ISummitService::class)->processPendingMediaUploads();
        $this->assertSame(1, $reload()->getAttempts());

        // the processor must release its lock when done; a missing finally would leave the
        // name locked and this acquire would throw
        $locks->releaseLock($name, $locks->acquireLock($name, 1));
    }

    /**
     * Every InsertSummitTestData presentation already carries one media upload; clear the chosen
     * presentation's materials so the test controls exactly which uploads get cloned.
     */
    private function presentationWithoutMaterials(): Presentation
    {
        $presentation = self::$summit->getPresentations()[0];
        // removeMediaUpload, not a bare collection removeElement: it also unsets the owning
        // side (PresentationID), so the removal is flushed and cloneEvent's reload cannot see it
        foreach ($presentation->getMediaUploads()->toArray() as $media_upload)
            $presentation->removeMediaUpload($media_upload);
        $this->assertCount(0, $presentation->getMaterials()->toArray(), 'fixture presentation has non-upload materials; remove them too');
        self::$em->flush();
        return $presentation;
    }

    private function presentationWithModernMediaUpload(): array
    {
        $file_type = new SummitMediaFileType();
        $file_type->setName('PPTX_' . rand(1, 100000));
        $file_type->setDescription('PPTX');
        $file_type->setAllowedExtensions('PPTX');
        self::$em->persist($file_type);

        $type = new SummitMediaUploadType();
        $type->setType($file_type);
        $type->setName('Deck');
        $type->setDescription('Deck');
        $type->setMaxSize(2048);
        $type->setMinUploadsQty(0);
        $type->setMaxUploadsQty(1);
        $type->setPrivateStorageType(IStorageTypesConstants::Local);
        $type->setPublicStorageType(IStorageTypesConstants::Local);
        self::$summit->addMediaUploadType($type);

        $presentation = $this->presentationWithoutMaterials();
        $upload = new PresentationMediaUpload();
        $upload->setName('deck');
        $upload->setFilename('deck.pptx');
        $upload->setMediaUploadType($type);
        $presentation->addMediaUpload($upload);
        // modern format, so the test proves the clone resets to legacy (ticket acceptance)
        $r = new \ReflectionProperty(PresentationMediaUpload::class, 'legacy_path_format');
        $r->setAccessible(true);
        $r->setValue($upload, false);
        $r = new \ReflectionProperty(PresentationMediaUpload::class, 'frozen_path_segment');
        $r->setAccessible(true);
        $r->setValue($upload, sprintf('%s-x/%s-y', self::$summit->getId(), $presentation->getId()));

        self::$em->persist(self::$summit);
        self::$em->flush();

        Storage::disk('local')->put($upload->getRelativePath(IStorageTypesConstants::PrivateType), 'private-bytes');
        Storage::disk('local')->put($upload->getRelativePath(IStorageTypesConstants::PublicType), 'public-bytes');
        return [$presentation, $upload];
    }

    public function testCloneEventQueuesCopyAndCopyLandsFiles(): void
    {
        Storage::fake('local');
        Bus::fake();
        [$presentation, $upload] = $this->presentationWithModernMediaUpload();

        $clone = App::make(ISummitService::class)->cloneEvent(self::$summit, $presentation->getId());

        $this->assertInstanceOf(Presentation::class, $clone);
        $clone_uploads = array_values($clone->getMediaUploads()->toArray());
        $this->assertCount(1, $clone_uploads);
        $clone_upload = $clone_uploads[0];
        $this->assertSame('deck.pptx', $clone_upload->getFilename());
        $this->assertStringEndsWith(
            sprintf('/%s/%s/deck.pptx', self::$summit->getId(), $clone->getId()),
            $clone_upload->getRelativePath(IStorageTypesConstants::PrivateType)
        );

        Bus::assertDispatchedTimes(CopyClonedMediaUploadFilesJob::class, 1);
        Bus::assertDispatched(CopyClonedMediaUploadFilesJob::class, function (CopyClonedMediaUploadFilesJob $job) use ($presentation, $upload, $clone, $clone_upload) {
            return $job->source_media_upload_id === $upload->getId()
                && $job->source_presentation_id === $presentation->getId()
                && $job->target_media_upload_id === $clone_upload->getId()
                && $job->target_presentation_id === $clone->getId()
                && $job->filename === 'deck.pptx';
        });

        $job = Bus::dispatched(CopyClonedMediaUploadFilesJob::class)->first();
        $job->handle(App::make(ISummitService::class));

        $disk = Storage::disk('local');
        $this->assertSame('private-bytes', $disk->get($clone_upload->getRelativePath(IStorageTypesConstants::PrivateType)));
        $this->assertSame('public-bytes', $disk->get($clone_upload->getRelativePath(IStorageTypesConstants::PublicType)));
        $this->assertSame('private-bytes', $disk->get($upload->getRelativePath(IStorageTypesConstants::PrivateType)));
    }

    /**
     * Both queues down AND the synchronous fallback failing: the clone is already committed, so
     * cloneEvent still returns it rather than surfacing the copy failure to the caller.
     */
    public function testCloneEventStillReturnsCloneWhenCopyDispatchFails(): void
    {
        Storage::fake('local');
        [$presentation, $upload] = $this->presentationWithModernMediaUpload();

        // every path JobDispatcher::withDbFallback takes (primary, database, sync) fails for the copy
        // job only; other jobs cloneEvent dispatches are swallowed as Bus::fake would
        $fail_copy = function ($job) {
            if ($job instanceof CopyClonedMediaUploadFilesJob) throw new \RuntimeException('queue down');
            return null;
        };
        Bus::shouldReceive('dispatch')->andReturnUsing($fail_copy);
        Bus::shouldReceive('dispatchSync')->atLeast()->once()->andReturnUsing($fail_copy);

        $clone = App::make(ISummitService::class)->cloneEvent(self::$summit, $presentation->getId());

        $this->assertInstanceOf(Presentation::class, $clone);
        $this->assertGreaterThan(0, $clone->getId());
        $this->assertNotSame($presentation->getId(), $clone->getId());

        // By the time cloneEvent returns, the cleanup call in its catch has already run
        // synchronously and removed the clone's upload from the in-memory collection too - so the
        // path has to be derived rather than read off the (already gone) clone upload entity. The
        // cloned upload is created via PresentationMediaUpload::createInstance(), which always starts
        // legacy_path_format=true, so its path is the legacy {mount}/Private/{summit_id}/{clone_id}/{filename}.
        $clone_id = $clone->getId();
        $clone_private_path = sprintf(
            '%s/%s/%s/%s/%s',
            Config::get('mediaupload.private_mounting_folder'),
            IStorageTypesConstants::PrivateType,
            self::$summit->getId(),
            $clone_id,
            $upload->getFilename()
        );

        $em = Registry::getManager(SilverstripeBaseModel::EntityManager);
        $em->clear();
        /** @var Presentation $reloaded_clone */
        $reloaded_clone = $em->find(Presentation::class, $clone_id);
        $this->assertCount(0, $reloaded_clone->getMediaUploads());
        $this->assertFalse(Storage::disk('local')->exists($clone_private_path));
    }

    public function testCloneEventRejectsEventFromAnotherSummit(): void
    {
        Storage::fake('local');
        Bus::fake();
        [$presentation] = $this->presentationWithModernMediaUpload();

        try {
            App::make(ISummitService::class)->cloneEvent(self::$summit2, $presentation->getId());
            $this->fail('an event was cloned into a summit it does not belong to');
        } catch (ValidationException $ex) {
            $this->assertSame(
                sprintf('Event %s does not belongs to summit id %s.', $presentation->getId(), self::$summit2->getId()),
                $ex->getMessage()
            );
        }

        Bus::assertNotDispatched(CopyClonedMediaUploadFilesJob::class);
    }

    public function testCloneEventWithoutMediaUploadsQueuesNothing(): void
    {
        Bus::fake();
        $presentation = $this->presentationWithoutMaterials();

        App::make(ISummitService::class)->cloneEvent(self::$summit, $presentation->getId());

        Bus::assertNotDispatched(CopyClonedMediaUploadFilesJob::class);
    }
}
