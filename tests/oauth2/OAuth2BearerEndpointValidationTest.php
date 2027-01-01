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

use App\Http\Middleware\OAuth2BearerAccessTokenRequestValidator;
use App\Models\ResourceServer\IApiEndpointRepository;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use LaravelDoctrine\ORM\Facades\Registry;

/**
 * Class OAuth2BearerEndpointValidationTest
 * Endpoint checks of the bearer token validator, through the real middleware.
 */
class OAuth2BearerEndpointValidationTest extends ProtectedApiTestCase
{
    // a protected route without 'auth.user', so only the validator decides
    private const Url   = '/api/v1/companies';
    private const Route = '/api/v1/companies';

    private $endpoint;

    private $scope_ids = [];

    private $foreign_scope_id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->endpoint = $this->db()->table('api_endpoints')
            ->where('route', self::Route)
            ->where('http_method', 'GET')
            ->first();
        $this->assertNotNull($this->endpoint);
        $this->scope_ids = $this->db()->table('endpoint_api_scopes')
            ->where('api_endpoint_id', $this->endpoint->id)
            ->pluck('scope_id')
            ->all();
    }

    protected function tearDown(): void
    {
        // the config DB is seeded once and shared by every test
        $this->db()->table('api_endpoints')->where('id', $this->endpoint->id)->update([
            'active' => $this->endpoint->active,
            'route'  => $this->endpoint->route,
        ]);
        $this->setEndpointScopes($this->scope_ids);
        if (!is_null($this->foreign_scope_id)) {
            $this->db()->table('api_scopes')->where('id', $this->foreign_scope_id)->delete();
        }
        parent::tearDown();
    }

    private function db()
    {
        return DB::connection('config');
    }

    private function setEndpointScopes(array $scope_ids): void
    {
        $this->db()->table('endpoint_api_scopes')->where('api_endpoint_id', $this->endpoint->id)->delete();
        foreach ($scope_ids as $scope_id) {
            $this->db()->table('endpoint_api_scopes')->insert([
                'api_endpoint_id' => $this->endpoint->id,
                'scope_id'        => $scope_id,
            ]);
        }
    }

    // requests share the process here, so drop the entities the previous one loaded
    private function getStatus(): int
    {
        Registry::resetManager('config');
        App::forgetInstance(IApiEndpointRepository::class);
        return $this->call('GET', self::Url, [], [], [], $this->getAuthHeaders())->getStatusCode();
    }

    public function testInactiveEndpointAnswers400(): void
    {
        $this->db()->table('api_endpoints')->where('id', $this->endpoint->id)->update(['active' => 0]);

        $this->assertSame(400, $this->getStatus());
    }

    public function testUnknownEndpointAnswers400(): void
    {
        $this->db()->table('api_endpoints')->where('id', $this->endpoint->id)
            ->update(['route' => self::Route . '/unregistered']);

        $this->assertSame(400, $this->getStatus());
    }

    public function testScopeChangeAnswers403OnceTheCacheIsFlushed(): void
    {
        $this->assertSame(200, $this->getStatus());

        // a scope the token does not have
        $scope = (array)$this->db()->table('api_scopes')->where('id', $this->scope_ids[0])->first();
        unset($scope['id']);
        $scope['name'] = 'https://testresource-server.openstack.org/scope-not-granted';
        $this->foreign_scope_id = $this->db()->table('api_scopes')->insertGetId($scope);
        $this->setEndpointScopes([$this->foreign_scope_id]);

        // still cached
        $this->assertSame(200, $this->getStatus());

        OAuth2BearerAccessTokenRequestValidator::flushEndpointCache();
        $this->assertSame(403, $this->getStatus());
    }
}
