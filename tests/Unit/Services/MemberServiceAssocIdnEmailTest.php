<?php namespace Tests\Unit\Services;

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
use App\Services\Model\IMemberService;
use Illuminate\Support\Facades\App;
use models\summit\SummitAttendee;
use models\summit\SummitOrder;
use Tests\InsertMemberTestData;
use Tests\InsertSummitTestData;
use Tests\TestCase;

/**
 * A member whose account email has an internationalized domain logs in: the attendees and the
 * orders bought for that address (stored punycode-encoded) must be linked to the account even
 * though Member::getEmail hands the unicode form to the lookups.
 *
 * Class MemberServiceAssocIdnEmailTest
 */
final class MemberServiceAssocIdnEmailTest extends TestCase
{
    use InsertSummitTestData;

    use InsertMemberTestData;

    protected function setUp(): void
    {
        parent::setUp();

        self::insertMemberTestData(IGroup::TrackChairs);
        self::$defaultMember = self::$member;
        self::insertSummitTestData();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        self::clearMemberTestData();
        parent::tearDown();
    }

    public function testAssocSummitOrdersLinksUnlinkedOrdersAndAttendeesOfMemberWithIdnEmail(): void
    {
        $idn_email = 'member-' . uniqid() . '@bücher.example';

        self::$member2->setEmail($idn_email);
        self::$em->persist(self::$member2);

        $attendee = new SummitAttendee();
        $attendee->setEmail($idn_email);
        $attendee->setFirstName('Idn');
        $attendee->setSurname('Attendee');
        self::$summit->addAttendee($attendee);
        self::$em->persist($attendee);

        $order = new SummitOrder();
        $order->setNumber('IDN ORDER ' . uniqid());
        $order->setOwnerFirstName('Idn');
        $order->setOwnerSurname('Owner');
        $order->setOwnerEmail($idn_email);
        $order->setPaymentMethodOffline();
        self::$summit->addOrder($order);
        self::$em->persist($order);
        self::$em->flush();

        $this->assertNull($attendee->getMember());
        $this->assertNull($order->getOwner());

        $member_id = self::$member2->getId();
        $attendee_id = $attendee->getId();
        $order_id = $order->getId();

        App::make(IMemberService::class)->assocSummitOrders($member_id);

        self::$em->clear();

        $attendee = self::$em->find(SummitAttendee::class, $attendee_id);
        $order = self::$em->find(SummitOrder::class, $order_id);

        $this->assertNotNull($attendee->getMember());
        $this->assertEquals($member_id, $attendee->getMember()->getId());
        $this->assertNotNull($order->getOwner());
        $this->assertEquals($member_id, $order->getOwner()->getId());
    }
}
