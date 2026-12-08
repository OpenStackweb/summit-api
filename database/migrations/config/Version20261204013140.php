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
use App\Security\SummitScopes;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Register the update-sponsor-services-statistics endpoint
 * (PUT /api/v1/summits/{id}/sponsors/{sponsor_id}/sponsorservices-statistics).
 *
 * The endpoint was added only to ApiEndpointsSeeder, which covers fresh installs. Deployed
 * environments without the row reject every call with 400 "API endpoint does not exits!",
 * so purchases-api cannot push a sponsor's purchase statistics after a payment.
 * The bulk route got its own migration (Version20260611155110); this one does the same for
 * the single-sponsor route, with the scope and authz groups of its seeder entry.
 *
 * Idempotent via WHERE NOT EXISTS inside the helper.
 */
final class Version20261204013140 extends AbstractMigration
{
    use APIEndpointsMigrationHelper;

    private const API_NAME = 'summits';
    private const ENDPOINT_NAME = 'update-sponsor-services-statistics';
    private const ENDPOINT_ROUTE = '/api/v1/summits/{id}/sponsors/{sponsor_id}/sponsorservices-statistics';

    public function getDescription(): string
    {
        return 'Register the update-sponsor-services-statistics endpoint with its scope and authz groups.';
    }

    public function up(Schema $schema): void
    {
        $this->registerEndpoint(
            self::API_NAME,
            self::ENDPOINT_NAME,
            self::ENDPOINT_ROUTE,
            'PUT',
            [SummitScopes::WriteSummitData],
            [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        );
    }

    public function down(Schema $schema): void
    {
        $this->unregisterEndpoint(self::API_NAME, self::ENDPOINT_NAME);
    }
}
