<?php namespace Database\Migrations\Model;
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

use Database\Utils\DBHelpers;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\DBAL\Schema\Schema as Schema;
use Illuminate\Support\Facades\DB;

/**
 * Class Version20261231190000
 *
 * One order extra question per external id on a summit, and one badge feature per name on a
 * summit. RegistrationIngestionService looks each of them up and creates it when it is missing.
 * The lock on the summit row used to make that run one request at a time; these unique indexes
 * are what now stops two simultaneous ingestions from creating the same one twice: the second
 * insert is refused with a duplicate key error and that attendee is ingested again.
 *
 * Questions without an external id (ExternalId IS NULL) are not limited. ExternalId is a
 * longtext, so its index is on the first 255 characters.
 *
 * @package Database\Migrations\Model
 */
class Version20261231190000 extends AbstractMigration
{
    const Indexes = [
        'SummitOrderExtraQuestionType' => [
            'IDX_SummitOrderExtraQuestionType_SummitID_ExternalId', '`SummitID`, `ExternalId`(255)',
        ],
        'SummitBadgeFeatureType' => [
            'IDX_SummitBadgeFeatureType_SummitID_Name', '`SummitID`, `Name`',
        ],
    ];

    /**
     * @param Schema $schema
     */
    public function up(Schema $schema): void
    {
        $database = DB::connection("model")->getDatabaseName();
        foreach (self::Indexes as $table => [$index, $columns]) {
            if (DBHelpers::existsIDX($database, $table, $index)) continue;
            $this->addSql(sprintf('ALTER TABLE `%s` ADD UNIQUE INDEX `%s` (%s) USING BTREE;', $table, $index, $columns));
        }
    }

    /**
     * @param Schema $schema
     */
    public function down(Schema $schema): void
    {
        $database = DB::connection("model")->getDatabaseName();
        foreach (self::Indexes as $table => [$index, $columns]) {
            if (!DBHelpers::existsIDX($database, $table, $index)) continue;
            $this->addSql(sprintf('ALTER TABLE `%s` DROP INDEX `%s`;', $table, $index));
        }
    }
}
