<?php namespace Database\Migrations\Config;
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
use App\Security\MemberScopes;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Register GET /api/v1/members/{member_id}, a member by id for admins.
 *
 * ApiEndpointsSeeder covers fresh installs only -- the k8s deploy flow does not re-run
 * seeders -- and OAuth2BearerAccessTokenRequestValidator rejects any route missing from
 * api_endpoints with a 400 before the controller runs. A deployed environment therefore
 * needs this row inserted by migration or the endpoint is unreachable.
 *
 * Same scope and groups as get-member-by-external-id: the admin serializer exposes the
 * member's emails and IdP id.
 *
 * DEPLOY ORDER: this migration must land with or before the application.
 *
 * Idempotent via WHERE NOT EXISTS inside the helper.
 */
final class Version20261221120000 extends AbstractMigration
{
    use APIEndpointsMigrationHelper;

    private const API_NAME = 'members';

    private const ENDPOINTS = [
        [
            'name' => 'get-member-by-id',
            'route' => '/api/v1/members/{member_id}',
            'http_method' => 'GET',
            'scopes' => [
                MemberScopes::ReadMemberData,
            ],
            'authz_groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
    ];

    public function getDescription(): string
    {
        return 'Register the member by id endpoint for admins.';
    }

    public function up(Schema $schema): void
    {
        $this->registerEndpoints(self::API_NAME, self::ENDPOINTS);
    }

    public function down(Schema $schema): void
    {
        $this->unregisterEndpoints(self::API_NAME, array_column(self::ENDPOINTS, 'name'));
    }
}
