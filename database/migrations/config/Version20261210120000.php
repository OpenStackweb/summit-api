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

use App\Security\MemberScopes;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Register GET /api/v1/members/all/companies, the authenticated twin of the public
 * /api/public/v1/members/all/companies that the public member directory flag now turns off.
 *
 * ApiEndpointsSeeder covers fresh installs only, and OAuth2BearerAccessTokenRequestValidator
 * rejects any route missing from api_endpoints with a 400, so deployed environments need this row.
 *
 * DEPLOY ORDER: this migration must land with or before the application.
 *
 * Idempotent via WHERE NOT EXISTS inside the helper.
 */
final class Version20261210120000 extends AbstractMigration
{
    use APIEndpointsMigrationHelper;

    private const API_NAME = 'members';

    private const ENDPOINT = 'get-member-companies';

    public function getDescription(): string
    {
        return 'Register the authenticated member companies endpoint.';
    }

    public function up(Schema $schema): void
    {
        $this->registerEndpoint(
            self::API_NAME,
            self::ENDPOINT,
            '/api/v1/members/all/companies',
            'GET',
            [MemberScopes::ReadMemberData]
        );
    }

    public function down(Schema $schema): void
    {
        $this->unregisterEndpoint(self::API_NAME, self::ENDPOINT);
    }
}
