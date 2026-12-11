<?php namespace App\Http\Controllers;
/**
 * Copyright 2015 OpenStack Foundation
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

use App\Security\SpeakerEmailAccess;
use utils\Filter;
use utils\FilterParser;

/**
 * Class RetrievePublishedSummitEventsBySummitStrategy
 * @package App\Http\Controllers
 */
class RetrievePublishedSummitEventsBySummitStrategy extends RetrieveAllSummitEventsBySummitStrategy
{
    /**
     * @return array
     */
    protected function getValidFilters()
    {
        $valid_filters = parent::getValidFilters();
        if (!$this->canQueryByEmail()) unset($valid_filters['speaker_email'], $valid_filters['created_by_email']);
        return $valid_filters;
    }

    /**
     * @return array
     */
    protected function getOrderRules(): array
    {
        $order_rules = parent::getOrderRules();
        if (!$this->canQueryByEmail()) $order_rules = array_values(array_diff($order_rules, ['created_by_email']));
        return $order_rules;
    }

    /**
     * email is never public (policy/profile-data-handling.md Rule 4). A caller who may not see it
     * can not filter or sort by it either, because that confirms an address the response hides:
     * every public route request, and a service token without the email scope.
     * @return bool
     */
    private function canQueryByEmail(): bool
    {
        return SpeakerEmailAccess::canQueryByEmail($this->resource_server_context);
    }

    /**
     * @return null|Filter
     */
    protected function buildFilter()
    {
        $filter = parent::buildFilter();
        $filter->addFilterCondition(FilterParser::buildFilter('published','==','1'));
        $filter->addFilterCondition(FilterParser::buildFilter('type_allows_publishing_dates','==','1'));
        $filter->addFilterCondition(FilterParser::buildFilter('type_allows_location','==','1'));
        return $filter;
    }
}
