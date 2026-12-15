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

use App\Models\Foundation\Main\IGroup;
use App\Models\Foundation\Summit\Repositories\ISummitOrderRepository;
use Illuminate\Support\Facades\App;
use models\summit\ISpeakerRegistrationRequestRepository;
use models\summit\ISummitAttendeeRepository;
use models\summit\SpeakerRegistrationRequest;
use models\summit\SummitAttendee;
use models\summit\SummitOrder;
use Tests\InsertMemberTestData;
use Tests\InsertSummitTestData;
use Tests\TestCase;

/**
 * Emails are stored punycode-encoded (the setters call PunnyCodeHelper::encodeEmail) but the
 * getters decode them, so callers routinely hand the repositories the unicode form of an
 * address whose domain is internationalized. Every lookup has to normalize its argument the
 * same way the setters store it, so that the unicode and the punycode form of an address find
 * the same row.
 *
 * Class IdnEmailLookupsTest
 */
final class IdnEmailLookupsTest extends TestCase
{
    use InsertSummitTestData;

    use InsertMemberTestData;

    private const IDN_DOMAIN = 'bücher.example';

    private const PUNYCODE_DOMAIN = 'xn--bcher-kva.example';

    private ISummitAttendeeRepository $attendee_repository;

    private ISummitOrderRepository $order_repository;

    protected function setUp(): void
    {
        parent::setUp();

        self::insertMemberTestData(IGroup::TrackChairs);
        self::$defaultMember = self::$member;
        self::insertSummitTestData();

        $this->attendee_repository = App::make(ISummitAttendeeRepository::class);
        $this->order_repository = App::make(ISummitOrderRepository::class);
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        self::clearMemberTestData();
        parent::tearDown();
    }

    /**
     * @return array{0: string, 1: string} the unicode and the punycode form of a fresh address
     */
    private function newIdnEmail(): array
    {
        $local = 'idn-' . uniqid();
        return [
            sprintf('%s@%s', $local, self::IDN_DOMAIN),
            sprintf('%s@%s', $local, self::PUNYCODE_DOMAIN),
        ];
    }

    /**
     * @param string $email address stored on the attendee itself
     * @param string|null $first_name
     * @param string|null $last_name
     * @return SummitAttendee
     */
    private function addAttendee(string $email, ?string $first_name = null, ?string $last_name = null): SummitAttendee
    {
        $attendee = new SummitAttendee();
        $attendee->setEmail($email);
        $attendee->setFirstName($first_name ?? 'Idn');
        $attendee->setSurname($last_name ?? 'Attendee');
        self::$summit->addAttendee($attendee);
        self::$em->persist($attendee);
        self::$em->flush();
        return $attendee;
    }

    public function testGetBySummitAndEmailFindsAttendeeStoredWithIdnEmail(): void
    {
        [$unicode, $punycode] = $this->newIdnEmail();
        $attendee = $this->addAttendee($unicode);

        foreach ([$unicode, $punycode, strtoupper($punycode), '  ' . $unicode . ' '] as $email) {
            $found = $this->attendee_repository->getBySummitAndEmail(self::$summit, $email);
            $this->assertNotNull($found, sprintf('no attendee found for %s', $email));
            $this->assertEquals($attendee->getId(), $found->getId());
        }
    }

    public function testGetBySummitAndEmailFindsAttendeeThroughMemberWithIdnEmail(): void
    {
        [$unicode, $punycode] = $this->newIdnEmail();

        // the attendee's own email is unrelated, the IDN address only lives on its member
        self::$member2->setEmail($unicode);
        self::$em->persist(self::$member2);

        $attendee = new SummitAttendee();
        $attendee->setEmail('unrelated-' . uniqid() . '@example.com');
        $attendee->setMember(self::$member2);
        $attendee->setFirstName('Idn');
        $attendee->setSurname('Member');
        self::$summit->addAttendee($attendee);
        self::$em->persist($attendee);
        self::$em->flush();

        foreach ([$unicode, $punycode] as $email) {
            $found = $this->attendee_repository->getBySummitAndEmail(self::$summit, $email);
            $this->assertNotNull($found, sprintf('no attendee found for %s', $email));
            $this->assertEquals($attendee->getId(), $found->getId());
        }
    }

    public function testGetBySummitAndEmailReturnsNullForEmptyEmail(): void
    {
        $this->assertNull($this->attendee_repository->getBySummitAndEmail(self::$summit, ''));
        $this->assertNull($this->attendee_repository->getBySummitAndEmail(self::$summit, '   '));
    }

    public function testGetBySummitAndEmailKeepsMatchingAsciiEmails(): void
    {
        $email = 'plain-' . uniqid() . '@example.com';
        $attendee = $this->addAttendee($email);

        foreach ([$email, strtoupper($email)] as $candidate) {
            $found = $this->attendee_repository->getBySummitAndEmail(self::$summit, $candidate);
            $this->assertNotNull($found);
            $this->assertEquals($attendee->getId(), $found->getId());
        }
        $this->assertNull($this->attendee_repository->getBySummitAndEmail(self::$summit, 'other-' . uniqid() . '@example.com'));
    }

    public function testGetByEmailFindsAttendeesStoredWithIdnEmail(): void
    {
        [$unicode, $punycode] = $this->newIdnEmail();
        $attendee = $this->addAttendee($unicode);

        foreach ([$unicode, $punycode] as $email) {
            $ids = array_map(fn(SummitAttendee $a) => $a->getId(), $this->attendee_repository->getByEmail($email));
            $this->assertEquals([$attendee->getId()], $ids, sprintf('wrong attendees for %s', $email));
        }
        $this->assertSame([], $this->attendee_repository->getByEmail(''));
    }

    public function testGetByEmailAndMemberNotSetFindsOnlyUnlinkedAttendees(): void
    {
        [$unicode, $punycode] = $this->newIdnEmail();
        $attendee = $this->addAttendee($unicode);

        foreach ([$unicode, $punycode] as $email) {
            $ids = array_map(fn(SummitAttendee $a) => $a->getId(), $this->attendee_repository->getByEmailAndMemberNotSet($email));
            $this->assertEquals([$attendee->getId()], $ids, sprintf('wrong attendees for %s', $email));
        }

        $attendee->setMember(self::$member2);
        self::$em->flush();

        foreach ([$unicode, $punycode] as $email) {
            $this->assertSame([], $this->attendee_repository->getByEmailAndMemberNotSet($email));
        }
        $this->assertSame([], $this->attendee_repository->getByEmailAndMemberNotSet(''));
    }

    public function testGetBySummitAndEmailAndFirstNameAndLastNameAndExternalIdFindsAttendeeStoredWithIdnEmail(): void
    {
        [$unicode, $punycode] = $this->newIdnEmail();
        $attendee = $this->addAttendee($unicode, 'Ida', 'Nesbit');
        $attendee->setExternalId('idn-ext-' . uniqid());
        self::$em->flush();

        foreach ([$unicode, $punycode] as $email) {
            $found = $this->attendee_repository->getBySummitAndEmailAndFirstNameAndLastNameAndExternalId
            (
                self::$summit,
                $email,
                'Ida',
                'Nesbit',
                $attendee->getExternalId()
            );
            $this->assertNotNull($found, sprintf('no attendee found for %s', $email));
            $this->assertEquals($attendee->getId(), $found->getId());
        }

        $this->assertNull(
            $this->attendee_repository->getBySummitAndEmailAndFirstNameAndLastNameAndExternalId(self::$summit, '', 'Ida')
        );
    }

    private function addOrder(string $owner_email): SummitOrder
    {
        $order = new SummitOrder();
        $order->setNumber('IDN ORDER ' . uniqid());
        $order->setOwnerFirstName('Idn');
        $order->setOwnerSurname('Owner');
        $order->setOwnerEmail($owner_email);
        $order->setPaymentMethodOffline();
        self::$summit->addOrder($order);
        self::$em->persist($order);
        self::$em->flush();
        return $order;
    }

    public function testGetAllByOwnerEmailAndOwnerNotSetFindsOrderStoredWithIdnEmail(): void
    {
        [$unicode, $punycode] = $this->newIdnEmail();
        $order = $this->addOrder($unicode);

        foreach ([$unicode, $punycode] as $email) {
            $ids = array_map(fn(SummitOrder $o) => $o->getId(), $this->order_repository->getAllByOwnerEmailAndOwnerNotSet($email));
            $this->assertEquals([$order->getId()], $ids, sprintf('wrong orders for %s', $email));
        }

        $order->setOwner(self::$member2);
        self::$em->flush();

        foreach ([$unicode, $punycode] as $email) {
            $this->assertSame([], $this->order_repository->getAllByOwnerEmailAndOwnerNotSet($email));
        }
        $this->assertSame([], $this->order_repository->getAllByOwnerEmailAndOwnerNotSet(''));
    }

    public function testGetAllByOwnerEmailFindsOrderStoredWithIdnEmail(): void
    {
        [$unicode, $punycode] = $this->newIdnEmail();
        $order = $this->addOrder($unicode);

        self::$em->beginTransaction();
        try {
            foreach ([$unicode, $punycode] as $email) {
                $ids = array_map(fn(SummitOrder $o) => $o->getId(), $this->order_repository->getAllByOwnerEmail($email));
                $this->assertEquals([$order->getId()], $ids, sprintf('wrong orders for %s', $email));
            }
            $this->assertSame([], $this->order_repository->getAllByOwnerEmail(''));
        } finally {
            self::$em->rollback();
        }
    }

    public function testSpeakerRegistrationRequestGetByEmailFindsRequestStoredWithIdnEmail(): void
    {
        [$unicode, $punycode] = $this->newIdnEmail();

        $request = new SpeakerRegistrationRequest();
        $request->setEmail($unicode);
        self::$em->persist($request);
        self::$em->flush();

        $repository = App::make(ISpeakerRegistrationRequestRepository::class);
        try {
            foreach ([$unicode, $punycode] as $email) {
                $found = $repository->getByEmail($email);
                $this->assertNotNull($found, sprintf('no request found for %s', $email));
                $this->assertEquals($request->getId(), $found->getId());
                $this->assertTrue($repository->existByEmail($email));
            }
            $this->assertNull($repository->getByEmail(''));
        } finally {
            self::$em->remove($request);
            self::$em->flush();
        }
    }
}
