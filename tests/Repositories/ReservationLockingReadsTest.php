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

use App\Models\Foundation\Summit\Factories\SummitOrderFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use models\summit\Summit;
use models\summit\SummitAttendee;
use models\summit\SummitAttendeeTicket;
use models\summit\SummitOrder;
use models\summit\SummitRegistrationPromoCode;
use models\summit\SummitTicketType;
use Tests\InsertSummitTestData;
use Tests\ProtectedApiTestCase;

/**
 * The locking reads of an order reservation (its ticket types and its promo codes) and of the
 * external registration ingestion (the order and the ticket, by their external ids) must lock
 * their own rows only.
 * A locking read locks the rows of every table it joins: while these queries joined the summit
 * they asked for an exclusive lock on the summit row, which the insert of any other order holds
 * in shared mode through its foreign key, and simultaneous reservations deadlocked.
 *
 * The lock on the summit row also made the ingestion look an external order up and create it
 * one request at a time. Without it, what stops two simultaneous ingestions from creating the
 * same external order twice is the unique index on SummitOrder (SummitID, ExternalId).
 */
final class ReservationLockingReadsTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    private const LockWaitTimeoutInSeconds = 2;

    private const ExternalOrderId = 'EXTERNAL-ORDER-1';

    private const ExternalAttendeeId = 'EXTERNAL-ATTENDEE-1';

    /** a second database session, standing for another request */
    private ?Connection $other_session = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::insertSummitTestData();
    }

    public function tearDown(): void
    {
        if (!is_null($this->other_session)) {
            if ($this->other_session->isTransactionActive()) {
                $this->other_session->rollBack();
            }
            $this->other_session->close();
        }
        self::clearSummitTestData();
        parent::tearDown();
    }

    public function testTicketTypeLockDoesNotWaitForASharedLockOnTheSummitRow(): void
    {
        $ticket_type_id = self::$default_ticket_type->getId();
        $this->holdSharedLockOnTheSummitRow();

        $ticket_types = $this->runLockingRead(function () use ($ticket_type_id) {
            return self::$em->getRepository(SummitTicketType::class)
                ->getByIdsExclusiveLock(self::$summit, [$ticket_type_id]);
        });

        $this->assertCount(1, $ticket_types);
        $this->assertEquals($ticket_type_id, $ticket_types[0]->getId());
    }

    public function testTicketTypeLockSkipsTheTicketTypesOfAnotherSummit(): void
    {
        $ticket_type_id = self::$default_ticket_type->getId();

        $ticket_types = $this->runLockingRead(function () use ($ticket_type_id) {
            return self::$em->getRepository(SummitTicketType::class)
                ->getByIdsExclusiveLock(self::$summit2, [$ticket_type_id]);
        });

        $this->assertCount(0, $ticket_types);
    }

    public function testPromoCodeLockDoesNotWaitForASharedLockOnTheSummitRow(): void
    {
        $promo_code_id = self::$default_discount_code->getId();
        $code = self::$default_discount_code->getCode();
        $this->holdSharedLockOnTheSummitRow();

        $promo_code = $this->runLockingRead(function () use ($code) {
            return self::$em->getRepository(SummitRegistrationPromoCode::class)
                ->getByValueExclusiveLock(self::$summit, $code);
        });

        $this->assertInstanceOf(SummitRegistrationPromoCode::class, $promo_code);
        $this->assertEquals($promo_code_id, $promo_code->getId());
    }

    public function testPromoCodeLockSkipsThePromoCodesOfAnotherSummit(): void
    {
        $code = self::$default_discount_code->getCode();

        $promo_code = $this->runLockingRead(function () use ($code) {
            return self::$em->getRepository(SummitRegistrationPromoCode::class)
                ->getByValueExclusiveLock(self::$summit2, $code);
        });

        $this->assertNull($promo_code);
    }

    public function testExternalOrderLockDoesNotWaitForASharedLockOnTheSummitRow(): void
    {
        $order_id = $this->insertExternalOrder();
        $this->holdSharedLockOnTheSummitRow();

        $order = $this->runLockingRead(function () {
            return self::$em->getRepository(SummitOrder::class)
                ->getByExternalIdAndSummitLockExclusive(self::$summit, self::ExternalOrderId);
        });

        $this->assertInstanceOf(SummitOrder::class, $order);
        $this->assertEquals($order_id, $order->getId());
    }

    public function testExternalOrderLockSkipsTheOrdersOfAnotherSummit(): void
    {
        $this->insertExternalOrder();

        $order = $this->runLockingRead(function () {
            return self::$em->getRepository(SummitOrder::class)
                ->getByExternalIdAndSummitLockExclusive(self::$summit2, self::ExternalOrderId);
        });

        $this->assertNull($order);
    }

    public function testExternalTicketLockDoesNotWaitForASharedLockOnTheSummitRow(): void
    {
        $ticket_id = $this->insertExternalTicket();
        $this->holdSharedLockOnTheSummitRow();

        $ticket = $this->runLockingRead(function () {
            return self::$em->getRepository(SummitAttendeeTicket::class)
                ->getBySummitAndExternalOrderIdAndExternalAttendeeIdExclusiveLock
                (
                    self::$summit, self::ExternalOrderId, self::ExternalAttendeeId
                );
        });

        $this->assertInstanceOf(SummitAttendeeTicket::class, $ticket);
        $this->assertEquals($ticket_id, $ticket->getId());
    }

    public function testExternalTicketLockSkipsTheTicketsOfAnotherSummit(): void
    {
        $this->insertExternalTicket();

        $ticket = $this->runLockingRead(function () {
            return self::$em->getRepository(SummitAttendeeTicket::class)
                ->getBySummitAndExternalOrderIdAndExternalAttendeeIdExclusiveLock
                (
                    self::$summit2, self::ExternalOrderId, self::ExternalAttendeeId
                );
        });

        $this->assertNull($ticket);
    }

    public function testTwoOrdersOfOneSummitCannotShareAnExternalId(): void
    {
        $this->insertOrderRow(self::$summit, self::ExternalOrderId);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertOrderRow(self::$summit, self::ExternalOrderId);
    }

    public function testOrdersOfDifferentSummitsCanShareAnExternalId(): void
    {
        $this->insertOrderRow(self::$summit, self::ExternalOrderId);
        $this->insertOrderRow(self::$summit2, self::ExternalOrderId);

        $this->assertEquals(2, $this->countOrderRows('ExternalId = ?', [self::ExternalOrderId]));
    }

    public function testOrdersWithoutAnExternalIdAreNotLimited(): void
    {
        $this->insertOrderRow(self::$summit, null);
        $this->insertOrderRow(self::$summit, null);

        $this->assertEquals(2, $this->countOrderRows('ExternalId IS NULL AND SummitID = ?', [self::$summit->getId()]));
    }

    /**
     * Inserts the order row directly, so a refused insert does not close the entity manager.
     */
    private function insertOrderRow(Summit $summit, ?string $external_id): void
    {
        self::$em->getConnection()->insert('SummitOrder', [
            'ClassName' => 'SummitOrder',
            'Number' => uniqid('TEST_', true),
            'ExternalId' => $external_id,
            'SummitID' => $summit->getId(),
        ]);
    }

    private function countOrderRows(string $where, array $params): int
    {
        return intval(self::$em->getConnection()->fetchOne('SELECT COUNT(*) FROM SummitOrder WHERE ' . $where, $params));
    }

    /**
     * An assigned ticket as the external registration feed ingestion creates it.
     */
    private function insertExternalTicket(): int
    {
        $order = self::$em->find(SummitOrder::class, $this->insertExternalOrder());

        $attendee = new SummitAttendee();
        $attendee->setEmail('external.attendee@example.com');
        $attendee->setFirstName('External');
        $attendee->setSurname('Attendee');
        self::$summit->addAttendee($attendee);

        $ticket = new SummitAttendeeTicket();
        $ticket->setExternalOrderId(self::ExternalOrderId);
        $ticket->setExternalAttendeeId(self::ExternalAttendeeId);
        $ticket->setTicketType(self::$default_ticket_type);
        $order->addTicket($ticket);
        $ticket->generateNumber();
        $attendee->addTicket($ticket);

        self::$em->persist($attendee);
        self::$em->persist($ticket);
        self::$em->flush();

        return $ticket->getId();
    }

    /**
     * An order as the external registration feed ingestion creates it.
     */
    private function insertExternalOrder(): int
    {
        $order = SummitOrderFactory::build(self::$summit, [
            'external_id' => self::ExternalOrderId,
            'owner_first_name' => 'External',
            'owner_last_name' => 'Buyer',
            'owner_email' => 'external.buyer@example.com',
        ]);
        $order->generateNumber();
        self::$summit->addOrder($order);
        self::$em->persist($order);
        self::$em->flush();

        return $order->getId();
    }

    /**
     * Takes, from another session, the lock the insert of an order holds on the summit
     * through its foreign key, and keeps it until tearDown.
     */
    private function holdSharedLockOnTheSummitRow(): void
    {
        $this->other_session = DriverManager::getConnection(self::$em->getConnection()->getParams());
        $this->other_session->beginTransaction();
        $this->other_session->executeQuery('SELECT ID FROM Summit WHERE ID = ? FOR SHARE', [self::$summit->getId()]);
    }

    /**
     * Runs a locking read inside a transaction that is rolled back, failing the test when
     * the read has to wait for a lock.
     *
     * @param callable $locking_read
     * @return mixed
     */
    private function runLockingRead(callable $locking_read)
    {
        $conn = self::$em->getConnection();
        $former_timeout = intval($conn->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout'));
        $conn->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::LockWaitTimeoutInSeconds);
        $conn->beginTransaction();
        try {
            return $locking_read();
        } catch (LockWaitTimeoutException $ex) {
            $this->fail('the locking read waited for a row of another table: ' . $ex->getMessage());
        } finally {
            $conn->rollBack();
            $conn->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $former_timeout);
        }
    }
}
