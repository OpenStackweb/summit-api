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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use LaravelDoctrine\ORM\Facades\Registry;
use Mockery;

/**
 * Class OAuth2EndpointLookupFailureTest
 * Behavior of the endpoint lookup when the config DB can not be reached, through the real middlewares.
 */
class OAuth2EndpointLookupFailureTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    private $config_db_port;

    protected function setUp(): void
    {
        // a group that is not allowed to read the check in log
        $this->setCurrentGroup(IGroup::SummitRoomAdministrators);
        parent::setUp();

        self::$service = new AccessTokenServiceStub([['slug' => IGroup::SummitRoomAdministrators]]);
        App::singleton(IAccessTokenService::class, function () { return self::$service; });
        self::$service->setUserId(self::$member->getUserExternalId());
        self::$service->setUserExternalId(self::$member->getUserExternalId());
        self::$service->setUserEmail(self::$member->getEmail());
        self::$service->setUserFirstName(self::$member->getFirstName());
        self::$service->setUserLastName(self::$member->getLastName());

        self::$defaultMember = self::$member;
        self::insertSummitTestData();
        $this->config_db_port = Config::get('database.connections.config.port');
    }

    protected function tearDown(): void
    {
        $this->setConfigDbPort($this->config_db_port);
        self::clearSummitTestData();
        parent::tearDown();
    }

    private function setConfigDbPort($port): void
    {
        Config::set('database.connections.config.port', $port);
        DB::purge('config');
        Registry::resetManager('config');
        App::forgetInstance(IApiEndpointRepository::class);
    }

    private function setCacheRedisPort($port): void
    {
        Config::set('database.redis.cache.port', $port);
        App::forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
        Cache::forgetDriver('redis');
    }

    private function takeConfigDbDown(): void
    {
        // nothing listens on this port
        $this->setConfigDbPort(1);
    }

    private function bringConfigDbBack(): void
    {
        $this->setConfigDbPort($this->config_db_port);
    }

    private function forgetUserAuthCache(): void
    {
        $route = '/api/v1/summits/{id}/attendees/{attendee_id}/check-in-logs';
        Cache::forget(sprintf('user_auth_endpoint_%s_GET', $route));
        Cache::forget(sprintf('user_auth_endpoint_%s_GET_%s', $route, self::$member->getId()));
    }

    private function getCheckInLogs(): int
    {
        $url = sprintf
        (
            '/api/v1/summits/%s/attendees/%s/check-in-logs',
            self::$summit->getId(),
            self::$summit->getAttendeeByMember(self::$defaultMember)->getId()
        );

        return $this->call('GET', $url, [], [], [], $this->getAuthHeaders())->getStatusCode();
    }

    public function testRequestSucceedsWhenCacheRedisIsDown(): void
    {
        $port = Config::get('database.redis.cache.port');
        try {
            // nothing listens on this port
            $this->setCacheRedisPort(1);
            // a protected route with no other use of the cache
            $this->assertSame(200, $this->call('GET', '/api/v1/companies', [], [], [], $this->getAuthHeaders())->getStatusCode());
        } finally {
            $this->setCacheRedisPort($port);
        }
    }

    public function testLookupFailureIsNotCached(): void
    {
        $this->takeConfigDbDown();
        $this->assertSame(400, $this->getCheckInLogs());

        // the DB is back: the endpoint must be looked up again, and the group check applies
        $this->bringConfigDbBack();
        $this->assertSame(403, $this->getCheckInLogs());
    }

    public function testGroupCheckFailsClosedWhenConfigDbIsDown(): void
    {
        // warms the validator cache
        $this->assertSame(403, $this->getCheckInLogs());
        // as after a deploy: the group check has to look the endpoint up again
        $this->forgetUserAuthCache();

        $this->takeConfigDbDown();
        $status = $this->getCheckInLogs();
        $this->assertGreaterThanOrEqual(400, $status);
    }

    public function testGroupCheckDeniesWhenEndpointIsNotFound(): void
    {
        $this->assertSame(403, $this->getCheckInLogs());
        $this->forgetUserAuthCache();

        // the validator still has the endpoint cached, but the group check does not find it
        $repository = Mockery::mock(IApiEndpointRepository::class);
        $repository->shouldReceive('getApiEndpointByUrlAndMethod')->once()->andReturn(null);
        App::instance(IApiEndpointRepository::class, $repository);

        $this->assertSame(403, $this->getCheckInLogs());
    }
}

