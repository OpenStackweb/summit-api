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
 * Class Version20261224023807
 *
 * One order per external id on a summit. RegistrationIngestionService looks an external
 * order up (DoctrineSummitOrderRepository::getByExternalIdAndSummitLockExclusive) and
 * creates it when it is missing. That lookup used to lock the summit row, which made the
 * look-up-and-create of a summit run one request at a time and deadlocked with order
 * reservations. It now locks only the order row, so this unique index is what stops two
 * simultaneous ingestions from creating the same external order twice: the second insert
 * is refused with a duplicate key error.
 *
 * Orders without an external id (ExternalId IS NULL) are not limited by it. The index
 * also serves that lookup, which read every order of the summit through the SummitID index.
 *
 * @package Database\Migrations\Model
 */
class Version20261224023807 extends AbstractMigration
{
    const TableName = 'SummitOrder';
    const IndexName = 'IDX_SummitOrder_SummitID_ExternalId';

    /**
     * @param Schema $schema
     */
    public function up(Schema $schema): void
    {
        if (DBHelpers::existsIDX(DB::connection("model")->getDatabaseName(), self::TableName, self::IndexName)) {
            return;
        }

        $sql = <<<SQL
ALTER TABLE `SummitOrder`
  ADD UNIQUE INDEX `IDX_SummitOrder_SummitID_ExternalId` (`SummitID`, `ExternalId`) USING BTREE;
SQL;
        $this->addSql($sql);
    }

    /**
     * @param Schema $schema
     */
    public function down(Schema $schema): void
    {
        if (DBHelpers::existsIDX(DB::connection("model")->getDatabaseName(), self::TableName, self::IndexName)) {
            $sql = <<<SQL
ALTER TABLE `SummitOrder` DROP INDEX `IDX_SummitOrder_SummitID_ExternalId`;
SQL;
            $this->addSql($sql);
        }
    }
}
