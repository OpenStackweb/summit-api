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
use App\Models\ResourceServer\IApiEndpointRepository;
use Illuminate\Support\Facades\App;

/**
 * Members of an allowed endpoint group (summit-registration-admins) can read the attendee check in log.
 *
 * The harness defaults both the persisted group and the token's IdP groups to administrator, which
 * would short-circuit the 'auth.user' endpoint group check, so both levers are replaced
 * (same approach as PresentationReopenAuthzTest; the duplication is deliberate).
 *
 * Class OAuth2SummitAttendeeCheckInLogAuthzAllowedTest
 * @package Tests
 */
class OAuth2SummitAttendeeCheckInLogAuthzAllowedTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    protected function setUp(): void
    {
        // lever 1: persisted group, must precede parent::setUp()
        $this->setCurrentGroup($this->allowedGroup());
        parent::setUp();

        // lever 2: IdP groups carried by the token
        self::$service = new AccessTokenServiceStub([['slug' => $this->allowedGroup()]]);
        App::singleton(IAccessTokenService::class, function () { return self::$service; });
        self::$service->setUserId(self::$member->getUserExternalId());
        self::$service->setUserExternalId(self::$member->getUserExternalId());
        self::$service->setUserEmail(self::$member->getEmail());
        self::$service->setUserFirstName(self::$member->getFirstName());
        self::$service->setUserLastName(self::$member->getLastName());

        self::$defaultMember = self::$member;
        self::insertSummitTestData();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    // the allowed, non admin group under test: overridden per group by the subclasses
    protected function allowedGroup(): string
    {
        return IGroup::SummitRegistrationAdmins;
    }

    private function attendeeId(): int
    {
        $attendee = self::$summit->getAttendeeByMember(self::$defaultMember);
        $this->assertNotNull($attendee);
        return $attendee->getId();
    }

    public function testIdentityIsNotAdmin(): void
    {
        $this->assertFalse(self::$member->isAdmin());
    }

    public function testGetCheckInLogs(): void
    {
        $this->action(
            "GET",
            "OAuth2SummitAttendeeCheckInLogApiController@getAllByAttendee",
            ['id' => self::$summit->getId(), 'attendee_id' => $this->attendeeId()],
            [],
            [],
            [],
            $this->getAuthHeaders()
        );
        $this->assertResponseStatus(200);
    }

    public function testGetCheckInLogsCSV(): void
    {
        $this->action(
            "GET",
            "OAuth2SummitAttendeeCheckInLogApiController@getAllByAttendeeCSV",
            ['id' => self::$summit->getId(), 'attendee_id' => $this->attendeeId()],
            [],
            [],
            [],
            $this->getAuthHeaders()
        );
        $this->assertResponseStatus(200);
    }

    public function testEndpointsAllowExactlyTheGroupsOfTheADR(): void
    {
        $expected = [
            IGroup::Administrators,
            IGroup::SummitAdministrators,
            IGroup::SummitRegistrationAdmins,
            IGroup::SuperAdmins,
        ];
        sort($expected);

        $repository = App::make(IApiEndpointRepository::class);
        $routes = [
            '/api/v1/summits/{id}/attendees/{attendee_id}/check-in-logs',
            '/api/v1/summits/{id}/attendees/{attendee_id}/check-in-logs/csv',
        ];

        foreach ($routes as $route) {
            $endpoint = $repository->getApiEndpointByUrlAndMethod($route, 'GET');
            $this->assertNotNull($endpoint, $route);
            $groups = [];
            foreach ($endpoint->getAuthzGroups() as $group) {
                $groups[] = $group->getSlug();
            }
            sort($groups);
            $this->assertEquals($expected, $groups, $route);
        }
    }
}
