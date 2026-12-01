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

use Doctrine\DBAL\Connection;
use Illuminate\Support\Facades\App;
use LaravelDoctrine\ORM\Facades\Registry;
use models\summit\ISummitEventRepository;
use models\summit\Presentation;
use models\utils\SilverstripeBaseModel;
use Tests\InsertSummitTestData;
use Tests\ProtectedApiTestCase;
use utils\FilterParser;
use utils\Order;
use utils\OrderElement;
use utils\PagingInfo;

/**
 * Regression test for the review_status filter of DoctrineSummitEventRepository.
 *
 * REVIEW_STATUS is a MySQL stored function that is created by hand on each server (see
 * Version20240531145157), so the collation of its return value follows whatever the database
 * default was at that moment and can differ from the collation of the application connection.
 * When it does, "REVIEW_STATUS(e.id) = :value" fails with MySQL error 1267 (Illegal mix of
 * collations) and the events list returns 500.
 *
 * The test installs a stand-in function whose return collation is deliberately different from
 * the connection one, which is the production condition, and checks the filter and the order
 * still work. A function that already exists in the database is put back afterwards.
 */
final class EventsReviewStatusFilterCollationTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    private ?string $previousFunctionDefinition = null;

    private bool $functionInstalled = false;

    protected function setUp(): void
    {
        parent::setUp();
        // DDL commits implicitly, so the function goes in before any fixture is written
        $this->installReviewStatusFunctionWithForeignCollation();
        self::insertSummitTestData();
    }

    public function tearDown(): void
    {
        try {
            self::clearSummitTestData();
        } finally {
            $this->restoreReviewStatusFunction();
            parent::tearDown();
        }
    }

    private function connection(): Connection
    {
        return Registry::getManager(SilverstripeBaseModel::EntityManager)->getConnection();
    }

    private function installReviewStatusFunctionWithForeignCollation(): void
    {
        $conn = $this->connection();

        $exists = (int)$conn->fetchOne(
            "SELECT COUNT(*) FROM information_schema.ROUTINES
             WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'REVIEW_STATUS' AND ROUTINE_TYPE = 'FUNCTION'"
        );
        if ($exists > 0) {
            $row = $conn->fetchAssociative('SHOW CREATE FUNCTION REVIEW_STATUS');
            $definition = $row['Create Function'] ?? null;
            if (empty($definition)) {
                $this->markTestSkipped('REVIEW_STATUS exists but its definition is not readable, so it could not be restored.');
            }
            $this->previousFunctionDefinition = $definition;
        }

        $sessionCollation = (string)$conn->fetchOne('SELECT @@collation_connection');
        $foreignCollation = $sessionCollation === 'utf8mb4_0900_ai_ci'
            ? 'utf8mb4_general_ci'
            : 'utf8mb4_0900_ai_ci';

        $conn->executeStatement('DROP FUNCTION IF EXISTS REVIEW_STATUS');
        $this->functionInstalled = true;
        $conn->executeStatement(<<<SQL
CREATE FUNCTION REVIEW_STATUS(ActivityID INT)
RETURNS VARCHAR(100) CHARSET utf8mb4 COLLATE {$foreignCollation} DETERMINISTIC
BEGIN
    DECLARE reviewStatus VARCHAR(100) CHARSET utf8mb4 COLLATE {$foreignCollation};
    SELECT CASE WHEN P.Status = 'Received' THEN 'Received' ELSE 'NotSubmitted' END
    FROM SummitEvent S
    LEFT JOIN Presentation P ON P.ID = S.ID
    WHERE S.ID = ActivityID INTO reviewStatus;
    RETURN reviewStatus;
END
SQL
        );

        $this->assertNotSame(
            $sessionCollation,
            (string)$conn->fetchOne('SELECT COLLATION(REVIEW_STATUS(0))'),
            'precondition: the function must return a collation other than the connection one'
        );
    }

    private function restoreReviewStatusFunction(): void
    {
        if (!$this->functionInstalled) return;
        $conn = $this->connection();
        $conn->executeStatement('DROP FUNCTION IF EXISTS REVIEW_STATUS');
        if (!is_null($this->previousFunctionDefinition)) {
            $conn->executeStatement($this->previousFunctionDefinition);
        }
        $this->functionInstalled = false;
    }

    private function newPresentation(string $label, ?string $status): Presentation
    {
        $presentation = new Presentation();
        self::$summit->addEvent($presentation);
        $presentation->setTitle(sprintf("Review Status Collation %s %s", $label, str_random(8)));
        $presentation->setAbstract("Review status collation abstract");
        $presentation->setCategory(self::$defaultTrack);
        $presentation->setType(self::$defaultPresentationType);
        if (!is_null($status)) {
            $presentation->setProgress(Presentation::PHASE_COMPLETE);
            $presentation->setStatus($status);
        }
        self::$default_selection_plan->addPresentation($presentation);
        self::$em->persist($presentation);
        return $presentation;
    }

    /**
     * @return int[]
     */
    private function eventIdsOnFirstPage(array $filters, array $allowedFields, Order $order): array
    {
        /** @var ISummitEventRepository $repo */
        $repo = App::make(ISummitEventRepository::class);
        $response = $repo->getAllByPage(
            new PagingInfo(1, 200),
            FilterParser::parse($filters, $allowedFields),
            $order
        );
        return array_map(fn($event) => $event->getId(), $response->getItems());
    }

    public function testFilterByReviewStatusWhenFunctionCollationDiffersFromConnection(): void
    {
        $received = $this->newPresentation('received', Presentation::STATUS_RECEIVED);
        $notSubmitted = $this->newPresentation('not-submitted', null);
        self::$em->flush();
        $receivedId = $received->getId();
        $notSubmittedId = $notSubmitted->getId();
        $summitId = self::$summit->getId();
        self::$em->clear();

        // newest first, so the two presentations above are on the page whatever the fixture seeds
        $ids = $this->eventIdsOnFirstPage(
            ['summit_id==' . $summitId, 'review_status==' . Presentation::ReviewStatusReceived],
            ['summit_id' => ['=='], 'review_status' => ['==']],
            new Order([OrderElement::buildDescFor('id')])
        );

        $this->assertContains($receivedId, $ids, 'a Received presentation must match review_status==Received');
        $this->assertNotContains($notSubmittedId, $ids, 'a presentation without status must not match review_status==Received');
    }

    public function testOrderByReviewStatusWhenFunctionCollationDiffersFromConnection(): void
    {
        $received = $this->newPresentation('received', Presentation::STATUS_RECEIVED);
        $notSubmitted = $this->newPresentation('not-submitted', null);
        self::$em->flush();
        $receivedId = $received->getId();
        $notSubmittedId = $notSubmitted->getId();
        $summitId = self::$summit->getId();
        self::$em->clear();

        // 'NotSubmitted' sorts before 'Received', so ascending order must list it first
        $ids = $this->eventIdsOnFirstPage(
            ['summit_id==' . $summitId, 'id==' . $receivedId . '||' . $notSubmittedId],
            ['summit_id' => ['=='], 'id' => ['==']],
            new Order([OrderElement::buildAscFor('review_status')])
        );

        $this->assertSame([$notSubmittedId, $receivedId], $ids);
    }
}
