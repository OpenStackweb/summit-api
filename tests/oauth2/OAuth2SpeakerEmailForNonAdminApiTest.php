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
use App\Models\ResourceServer\IAccessTokenService;
use Illuminate\Support\Facades\App;
use ModelSerializers\SerializerRegistry;

/**
 * Class OAuth2SpeakerEmailForNonAdminApiTest
 * @package Tests
 */
final class OAuth2SpeakerEmailForNonAdminApiTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    private $original_registry;

    protected function setUp(): void
    {
        $this->setCurrentGroup(IGroup::FoundationMembers);
        parent::setUp();

        // SerializerRegistry is a process-wide singleton that keeps the request context of the
        // first application it was built in. Rebuild it for this test's application, as a real
        // request would, and hand the previous one back in tearDown.
        $prop = new \ReflectionProperty(SerializerRegistry::class, 'instance');
        $this->original_registry = $prop->getValue();
        $prop->setValue(null, null);

        // the default stub reports the administrators IdP group, which would make isAdmin() true
        self::$service = new AccessTokenServiceStub([]);
        App::singleton(IAccessTokenService::class, function () { return self::$service; });
        self::$service->setUserId(self::$member->getUserExternalId());
        self::$service->setUserExternalId(self::$member->getUserExternalId());
        self::$service->setUserEmail(self::$member->getEmail());
        self::$service->setUserFirstName(self::$member->getFirstName());
        self::$service->setUserLastName(self::$member->getLastName());

        self::$defaultMember = self::$member;
        self::$defaultMember2 = self::$member2;
        self::insertSummitTestData();
        self::$member->setPublicProfileShowEmail(true);
        self::$presentations[0]->setCreatedBy(self::$member);
        self::$em->flush();

        $this->assertFalse(self::$member->isAdmin(true));
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        (new \ReflectionProperty(SerializerRegistry::class, 'instance'))->setValue(null, $this->original_registry);
        parent::tearDown();
    }

    private function summitUri(string $suffix): string
    {
        return sprintf('/api/v1/summits/%s/%s', self::$summit->getId(), $suffix);
    }

    public function testSignedInNonAdminStillFiltersAndOrdersSpeakersByEmail()
    {
        $email = self::$member->getEmail();

        $response = $this->call('GET', $this->summitUri('speakers'), [
            'filter' => ['email==' . $email, 'presentations_submitter_email==' . $email],
            'order' => '+email',
        ], [], [], $this->getAuthHeaders());

        $this->assertResponseStatus(200);
        $speakers = json_decode($response->getContent())->data;
        $this->assertCount(1, $speakers);
        $this->assertEquals(self::$defaultSpeaker->getId(), $speakers[0]->id);
        $this->assertNotSame('', $speakers[0]->email);
    }

    public function testSignedInNonAdminStillFiltersAndOrdersPublishedEventsByEmail()
    {
        $email = self::$member->getEmail();

        $response = $this->call('GET', $this->summitUri('events/published'), [
            'filter' => ['speaker_email==' . $email, 'created_by_email==' . $email],
            'order' => '+created_by_email',
        ], [], [], $this->getAuthHeaders());

        $this->assertResponseStatus(200);
        $this->assertEquals(1, json_decode($response->getContent())->total);
    }
}
