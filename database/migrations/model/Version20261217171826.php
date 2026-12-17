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
 * Class Version20261217171826
 *
 * Supports the submitters queries of DoctrineMemberRepository, which look up the
 * presentations of a summit by creator (SummitID = ? AND CreatedByID = ?, joining
 * CategoryID and TypeID): the selection status filters and the phase 2 count of
 * getUniqueActivitiesCountBySummit(). SummitEvent only had single-column indexes
 * on SummitID and CreatedByID.
 *
 * The same index may already exist under the name proposed by the UC query
 * analysis (SummitID_CreatedByID_CategoryID_TypeID) if it was created by hand;
 * in that case it is not created again.
 *
 * @package Database\Migrations\Model
 */
class Version20261217171826 extends AbstractMigration
{
    const TableName = 'SummitEvent';
    const IndexName = 'IDX_SummitEvent_SummitID_CreatedByID_CategoryID_TypeID';
    const LegacyIndexName = 'SummitID_CreatedByID_CategoryID_TypeID';

    /**
     * @param Schema $schema
     */
    public function up(Schema $schema): void
    {
        $db = DB::connection("model")->getDatabaseName();
        if (DBHelpers::existsIDX($db, self::TableName, self::IndexName) ||
            DBHelpers::existsIDX($db, self::TableName, self::LegacyIndexName)) {
            return;
        }

        $sql = <<<SQL
ALTER TABLE `SummitEvent`
  ADD INDEX `IDX_SummitEvent_SummitID_CreatedByID_CategoryID_TypeID` (`SummitID`, `CreatedByID`, `CategoryID`, `TypeID`) USING BTREE;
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
ALTER TABLE `SummitEvent` DROP INDEX `IDX_SummitEvent_SummitID_CreatedByID_CategoryID_TypeID`;
SQL;
            $this->addSql($sql);
        }
    }
}
