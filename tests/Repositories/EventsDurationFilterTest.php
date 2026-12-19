<?php namespace Tests\Repositories;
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
use LaravelDoctrine\ORM\Facades\Registry;
use models\summit\ISummitEventRepository;
use models\summit\SummitEvent;
use models\utils\SilverstripeBaseModel;
use Tests\InsertSummitTestData;
use Tests\ProtectedApiTestCase;
use utils\FilterParser;
use utils\Order;
use utils\OrderElement;
use utils\PagingInfo;

/**
 * The duration filter of the event listings must restrict the result set, using the
 * same duration the listings sort by: the span between start and end date when both
 * are set, otherwise the stored duration.
 */
final class EventsDurationFilterTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    private const AllowedFields = [
        'summit_id' => ['=='],
        'id' => ['=='],
        'duration' => ['>', '<', '<=', '>=', '==', '[]'],
    ];

    /** scheduled 30 minutes, stored duration deliberately different */
    private int $scheduled30MinId;
    /** unscheduled, stored duration 60 minutes */
    private int $unscheduled60MinId;
    /** unscheduled, stored duration 120 minutes */
    private int $unscheduled120MinId;

    protected function setUp(): void
    {
        parent::setUp();
        self::insertSummitTestData();

        $this->scheduled30MinId = $this->newEvent('scheduled-30');
        $this->unscheduled60MinId = $this->newEvent('unscheduled-60');
        $this->unscheduled120MinId = $this->newEvent('unscheduled-120');
        self::$em->flush();

        // write the columns directly so the stored duration and the dates can disagree,
        // which the model setters do not allow
        $conn = Registry::getManager(SilverstripeBaseModel::EntityManager)->getConnection();
        $conn->executeStatement(
            "UPDATE SummitEvent SET StartDate = '2030-01-01 10:00:00', EndDate = '2030-01-01 10:30:00', DurationInSeconds = 99999 WHERE ID = ?",
            [$this->scheduled30MinId]
        );
        $conn->executeStatement(
            'UPDATE SummitEvent SET StartDate = NULL, EndDate = NULL, DurationInSeconds = 3600 WHERE ID = ?',
            [$this->unscheduled60MinId]
        );
        $conn->executeStatement(
            'UPDATE SummitEvent SET StartDate = NULL, EndDate = NULL, DurationInSeconds = 7200 WHERE ID = ?',
            [$this->unscheduled120MinId]
        );
        self::$em->clear();
    }

    public function tearDown(): void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    private function newEvent(string $label): int
    {
        $event = new SummitEvent();
        self::$summit->addEvent($event);
        $event->setTitle(sprintf('Duration Filter %s %s', $label, str_random(8)));
        $event->setType(self::$defaultEventType);
        self::$em->persist($event);
        self::$em->flush();
        return $event->getId();
    }

    /**
     * @return int[] ids of the three test events that match the duration filter, ascending
     */
    private function idsMatching(string $durationFilter): array
    {
        /** @var ISummitEventRepository $repo */
        $repo = App::make(ISummitEventRepository::class);
        $response = $repo->getAllByPage(
            new PagingInfo(1, 100),
            FilterParser::parse([
                'summit_id==' . self::$summit->getId(),
                sprintf('id==%s||%s||%s', $this->scheduled30MinId, $this->unscheduled60MinId, $this->unscheduled120MinId),
                $durationFilter,
            ], self::AllowedFields),
            new Order([OrderElement::buildAscFor('id')])
        );
        return array_map(fn($event) => $event->getId(), $response->getItems());
    }

    public function testGreaterThanUsesTheDatesWhenTheEventIsScheduled(): void
    {
        // the scheduled event spans 1800s; its stored 99999 must not count
        $this->assertSame(
            [$this->unscheduled60MinId, $this->unscheduled120MinId],
            $this->idsMatching('duration>3000')
        );
    }

    public function testLowerThan(): void
    {
        $this->assertSame([$this->scheduled30MinId], $this->idsMatching('duration<3600'));
    }

    public function testLowerOrEqualAndGreaterOrEqual(): void
    {
        $this->assertSame([$this->scheduled30MinId, $this->unscheduled60MinId], $this->idsMatching('duration<=3600'));
        $this->assertSame([$this->unscheduled120MinId], $this->idsMatching('duration>=7200'));
    }

    public function testEqualUsesTheStoredDurationWhenTheEventIsNotScheduled(): void
    {
        $this->assertSame([$this->unscheduled60MinId], $this->idsMatching('duration==3600'));
        $this->assertSame([$this->scheduled30MinId], $this->idsMatching('duration==1800'));
    }

    public function testBetweenIsInclusive(): void
    {
        $this->assertSame(
            [$this->scheduled30MinId, $this->unscheduled60MinId],
            $this->idsMatching('duration[]1800&&3600')
        );
    }

    public function testFilterMatchingNothingReturnsNoEvents(): void
    {
        // the dev report: duration>5999940 (99999 minutes) returned every event
        $this->assertSame([], $this->idsMatching('duration>5999940'));
    }

    public function testFastCountHonoursTheFilter(): void
    {
        /** @var ISummitEventRepository $repo */
        $repo = App::make(ISummitEventRepository::class);
        $response = $repo->getAllByPage(
            new PagingInfo(1, 100),
            FilterParser::parse([
                'summit_id==' . self::$summit->getId(),
                sprintf('id==%s||%s||%s', $this->scheduled30MinId, $this->unscheduled60MinId, $this->unscheduled120MinId),
                'duration>3000',
            ], self::AllowedFields),
            new Order([OrderElement::buildAscFor('id')])
        );
        $this->assertSame(2, $response->getTotal());
    }
}
