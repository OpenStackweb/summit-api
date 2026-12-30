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

use App\Jobs\CopyClonedMediaUploadFilesJob;
use App\Models\Foundation\Main\IGroup;
use App\Models\ResourceServer\IAccessTokenService;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Bus;
use models\summit\Summit;

/**
 * Cloning makes the caller the creator of the clone, which exposes its private media upload links,
 * so it must only be allowed on summits the caller has access to.
 * The identity is a summit-registration-administrators member (not a global admin).
 * Class OAuth2SummitEventsCloneAuthzTest
 * @package Tests
 */
class OAuth2SummitEventsCloneAuthzTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    protected function setUp(): void
    {
        $this->setCurrentGroup(IGroup::SummitRegistrationAdmins);
        parent::setUp();

        // the default stub reports the administrators IdP group, which would make isAdmin() true
        self::$service = new AccessTokenServiceStub([['slug' => IGroup::SummitRegistrationAdmins]]);
        App::singleton(IAccessTokenService::class, function () { return self::$service; });
        self::$service->setUserId(self::$member->getUserExternalId());
        self::$service->setUserExternalId(self::$member->getUserExternalId());
        self::$service->setUserEmail(self::$member->getEmail());
        self::$service->setUserFirstName(self::$member->getFirstName());
        self::$service->setUserLastName(self::$member->getLastName());

        self::insertSummitTestData();
        Bus::fake();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    private function scopeMemberTo(Summit $summit): void
    {
        self::$summit_permission_group->clearSummits();
        self::$summit_permission_group->addSummit($summit);
        self::$summit_permission_group->addMember(self::$member);
        self::$em->flush();

        $this->assertFalse(self::$member->isAdmin(true));
        $this->assertSame($summit === self::$summit, self::$member->isSummitAllowed(self::$summit));
    }

    // fixture presentations carry one media upload each, so a clone that goes through queues a copy
    private function clonePresentation(): void
    {
        $this->action(
            "POST",
            "OAuth2SummitEventsApiController@cloneEvent",
            ['id' => self::$summit->getId(), 'event_id' => self::$summit->getPresentations()[0]->getId()],
            [], [], [],
            $this->getAuthHeaders()
        );
    }

    public function testCanCloneOnAllowedSummit()
    {
        $this->scopeMemberTo(self::$summit);

        $this->clonePresentation();

        $this->assertResponseStatus(201);
        Bus::assertDispatchedTimes(CopyClonedMediaUploadFilesJob::class, 1);
    }

    public function testCannotCloneOnAnotherSummit()
    {
        $this->scopeMemberTo(self::$summit2);

        $this->clonePresentation();

        $this->assertResponseStatus(403);
        Bus::assertNotDispatched(CopyClonedMediaUploadFilesJob::class);
    }
}
