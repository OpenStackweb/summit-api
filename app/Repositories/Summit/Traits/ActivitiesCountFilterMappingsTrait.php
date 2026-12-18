<?php namespace App\Repositories\Summit\Traits;
/*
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

use models\summit\Presentation;
use models\summit\SummitSelectedPresentation;
use models\summit\SummitSelectedPresentationList;
use utils\Filter;
use utils\FilterElement;
use utils\SQLRawFilterMapping;
use utils\SQLSwitchFilterMapping;

/**
 * Trait ActivitiesCountFilterMappingsTrait
 *
 * Phase-2 filter mappings for the speakers/submitters activities count.
 *
 * Those endpoints resolve WHICH people match the request filter in phase 1 (the DQL
 * conditions of each repository's getFilterMappings), then count the presentations of
 * those people in phase 2. Phase 2 needs the same presentation-level conditions, only
 * expressed against the physical presentation row rather than against the person, or a
 * filter such as has_published_presentations counts the unpublished presentations of the
 * matched speakers too.
 *
 * Person-level filters (id, not_id, first_name, last_name, email, full_name, member_id,
 * member_user_external_id, is_speaker) are absent on purpose: they only decide who
 * matches. Filter::toRawSQL skips whatever it has no mapping for, which leaves the count
 * unrestricted for them, and both repositories share this list because the conditions
 * correlate to the presentation, not to the role the person plays on it.
 *
 * An unmapped field inside an OR group is a different case: skipping it there would
 * narrow the group to only the branches phase 2 can express, e.g. summit-admin's term
 * search ORs full_name/first_name/last_name/email (unmapped) with presentations_title/
 * presentations_abstract (mapped) -- narrowing would count nothing for a person matched
 * through their name alone. `Filter::toRawSQL` (fntechgit/base-api-utils-lv) drops such a
 * group entirely instead, so it does not restrict the count at all; every
 * presentation of the matched person is counted, which over-counts for people matched
 * through a presentation branch but never reads as "0 Activities" for a match phase 2
 * cannot express. The behaviour is pinned by
 * testActivitiesCountWithAnOredPersonLevelFilterCountsEveryPresentation in both
 * repository test suites.
 *
 * @package App\Repositories\Summit\Traits
 */
trait ActivitiesCountFilterMappingsTrait
{
    /**
     * The selection-status filters phase 1 reads per person ("has at least one ... "), so
     * several of them can match one person through different presentations. Published
     * belongs here too: pending and rejected require E.Published = 0, so AND-ing them with
     * a published flag demands a row that is both -- no row can be.
     */
    private const SELECTION_STATUS_FILTERS = [
        'has_published_presentations',
        'has_pending_presentations',
        'has_accepted_presentations',
        'has_alternate_presentations',
        'has_rejected_presentations',
    ];

    /**
     * Turns the request filter into the phase-2 WHERE fragment and the bindings the
     * statement needs.
     *
     * Contract for the caller: the statement selects from `SummitEvent E` joined to
     * `Presentation P`, binds the summit as `:summit_id`, and appends the fragment to its
     * own WHERE. The fragment is empty when no presentation-level filter applies.
     *
     * The selection-status filters (SELECTION_STATUS_FILTERS) are handled apart from
     * the rest when they stand alone: phase 1 reads them per person ("has at least one
     * accepted presentation"), so a request combining two of them with AND (e.g. the
     * "Accepted & Rejected" option in summit-admin, or Published plus Pending Submissions)
     * asks for a person who has one presentation of each status, not for a single
     * presentation that is both -- no row can satisfy that literally. The standalone `== true` conditions among them are
     * therefore OR'd together (the union of the matched statuses), while `== false` stays
     * neutral exactly as it already is for every other filter, and the resulting group is
     * AND'd with the rest of the presentation-level filters same as before.
     *
     * A status inside an OR group of the request ("title contains foo OR accepted") is not
     * standalone: the group says which presentations qualify, so it is rendered whole,
     * status branch included, with the rest of the filters. Pulling the status branch out
     * of the group would make it mandatory and drop its sibling branches, undercounting.
     * A group that also holds a field phase 2 has no mapping for is dropped in full, as
     * for any other filter.
     *
     * @param Filter|null $filter
     * @param int $summit_id
     * @return array [string $extra_filters, array $bindings]
     */
    protected function buildActivitiesCountFilter(?Filter $filter, int $summit_id): array
    {
        $extra_filters = '';
        $bindings = ['summit_id' => $summit_id];

        if (!is_null($filter)) {
            $mappings = $this->getActivitiesCountFilterMappings();

            // Standalone status elements are set aside to be OR'd; everything else, OR
            // groups holding a status included, goes through toRawSQL with every mapping.
            $standalone_status = [];
            $rest = new Filter();
            [$elements, $ops] = $this->getFilterStructure($filter);
            foreach ($elements as $idx => $element) {
                if ($element instanceof FilterElement
                    && in_array($element->getField(), self::SELECTION_STATUS_FILTERS, true)) {
                    $standalone_status[] = $element;
                    continue;
                }
                $rest->addFilterCondition($element, $ops[$idx] ?? Filter::MainOperatorAnd);
            }

            $where = $rest->toRawSQL($mappings);
            if (!empty($where)) {
                $extra_filters .= ' AND (' . $where . ')';
                $bindings = array_merge($bindings, $rest->getSQLBindings());
            }

            $status_conditions = [];
            foreach ($standalone_status as $element) {
                $condition = $mappings[$element->getField()]->toRawSQL($element);
                if ($condition === '' || $condition === '( ' . SQLSwitchFilterMapping::NoRestriction . ' )') continue;
                $status_conditions[] = $condition;
            }
            if (!empty($status_conditions)) {
                $extra_filters .= ' AND (' . implode(' OR ', $status_conditions) . ')';
            }
        }

        return [$extra_filters, $bindings];
    }

    /**
     * The conditions of a Filter as it was built: a FilterElement per top-level condition,
     * an array of them for an OR group, and the operator that joins each to the previous.
     *
     * Filter::getFilter flattens OR groups, so it cannot tell a standalone element from a
     * grouped one, and Filter exposes no accessor for its structure. Read it by reflection
     * here, in one place, until the library offers one.
     *
     * @param Filter $filter
     * @return array [array $elements, array $ops]
     */
    private function getFilterStructure(Filter $filter): array
    {
        $class = new \ReflectionClass(Filter::class);
        return [
            $class->getProperty('filters')->getValue($filter),
            $class->getProperty('ops')->getValue($filter),
        ];
    }

    /**
     * Aliases the conditions correlate to: SummitEvent E, Presentation P.
     *
     * The selection-status semantics are copied from the phase-1 DQL mappings, not
     * re-derived. PresentationMediaUpload is a JOINED subclass of PresentationMaterial,
     * so its PresentationID column lives on the parent table and the type on the child.
     *
     * @return array
     */
    private function getActivitiesCountFilterMappings(): array
    {
        return [
            'presentations_track_id' => new SQLRawFilterMapping(
                'E.CategoryID :operator :value'
            ),
            'presentations_track_group_id' => new SQLRawFilterMapping(
                'EXISTS (
                     SELECT 1
                     FROM PresentationCategoryGroup_Categories __cg
                     WHERE __cg.PresentationCategoryID = E.CategoryID
                         AND __cg.PresentationCategoryGroupID :operator :value
                 )'
            ),
            'presentations_selection_plan_id' => new SQLRawFilterMapping(
                'P.SelectionPlanID :operator :value'
            ),
            'presentations_type_id' => new SQLRawFilterMapping(
                'E.TypeID :operator :value'
            ),
            'presentations_title' => new SQLRawFilterMapping(
                'LOWER(E.Title) :operator LOWER(:value)'
            ),
            'presentations_abstract' => new SQLRawFilterMapping(
                'LOWER(E.Abstract) :operator LOWER(:value)'
            ),
            'presentations_submitter_full_name' => new SQLRawFilterMapping(
                "EXISTS (
                     SELECT 1
                     FROM `Member` __sub
                     WHERE __sub.ID = E.CreatedByID
                         AND CONCAT(LOWER(__sub.FirstName), ' ', LOWER(__sub.Surname)) :operator LOWER(:value)
                 )"
            ),
            'presentations_submitter_email' => new SQLRawFilterMapping(
                'EXISTS (
                     SELECT 1
                     FROM `Member` __sub
                     WHERE __sub.ID = E.CreatedByID
                         AND LOWER(__sub.Email) :operator LOWER(:value)
                 )'
            ),
            'has_media_upload_with_type' => new SQLRawFilterMapping(
                'EXISTS (
                     SELECT 1
                     FROM PresentationMediaUpload __mu
                     INNER JOIN PresentationMaterial __mat ON __mat.ID = __mu.ID
                     WHERE __mat.PresentationID = E.ID
                         AND __mu.SummitMediaUploadTypeID :operator :value
                 )'
            ),
            'has_not_media_upload_with_type' => new SQLRawFilterMapping(
                'NOT EXISTS (
                     SELECT 1
                     FROM PresentationMediaUpload __mu
                     INNER JOIN PresentationMaterial __mat ON __mat.ID = __mu.ID
                     WHERE __mat.PresentationID = E.ID
                         AND __mu.SummitMediaUploadTypeID :operator :value
                 )'
            ),
            // The == false side of every status filter must not restrict the count: a
            // person matched by it has no presentation with that status among the ones
            // that pass the remaining presentation-level filters, so all of them qualify.
            'has_published_presentations' => new SQLSwitchFilterMapping([
                'true' => 'E.Published = 1',
                'false' => SQLSwitchFilterMapping::NoRestriction,
            ]),
            'has_pending_presentations' => new SQLSwitchFilterMapping([
                // pending = not published, not yet received (an unfinished submission or a
                // finished one whose status is not Received) and absent from every
                // Group/Session list, as in the phase-1 mapping. Unlike rejected, the
                // phase-1 subquery does not look at the list Collection, so neither does this
                'true' => sprintf(
                    'E.Published = 0
                     AND (P.Progress != %1$d OR P.Status IS NULL OR P.Status != \'%2$s\')
                     AND NOT EXISTS (
                         SELECT 1
                         FROM SummitSelectedPresentation __sp
                         INNER JOIN SummitSelectedPresentationList __spl ON __spl.ID = __sp.SummitSelectedPresentationListID
                         WHERE __sp.PresentationID = E.ID
                             AND __spl.ListType = \'%3$s\'
                             AND __spl.ListClass = \'%4$s\'
                     )',
                    Presentation::PHASE_COMPLETE,
                    Presentation::STATUS_RECEIVED,
                    SummitSelectedPresentationList::Group,
                    SummitSelectedPresentationList::Session
                ),
                'false' => SQLSwitchFilterMapping::NoRestriction,
            ]),
            'has_accepted_presentations' => new SQLSwitchFilterMapping([
                // accepted = selected within the track session count, or published
                'true' => sprintf(
                    'EXISTS (
                         SELECT 1
                         FROM SummitSelectedPresentation __sp
                         INNER JOIN SummitSelectedPresentationList __spl ON __spl.ID = __sp.SummitSelectedPresentationListID
                         INNER JOIN PresentationCategory __cat ON __cat.ID = E.CategoryID
                         WHERE __sp.PresentationID = E.ID
                             AND __sp.Collection = \'%1$s\'
                             AND __spl.ListType = \'%2$s\'
                             AND __spl.ListClass = \'%3$s\'
                             AND __sp.`Order` IS NOT NULL
                             AND __sp.`Order` <= __cat.SessionCount
                     ) OR E.Published = 1',
                    SummitSelectedPresentation::CollectionSelected,
                    SummitSelectedPresentationList::Group,
                    SummitSelectedPresentationList::Session
                ),
                'false' => SQLSwitchFilterMapping::NoRestriction,
            ]),
            'has_alternate_presentations' => new SQLSwitchFilterMapping([
                // alternate = selected beyond the track session count
                'true' => sprintf(
                    'EXISTS (
                         SELECT 1
                         FROM SummitSelectedPresentation __sp
                         INNER JOIN SummitSelectedPresentationList __spl ON __spl.ID = __sp.SummitSelectedPresentationListID
                         INNER JOIN PresentationCategory __cat ON __cat.ID = E.CategoryID
                         WHERE __sp.PresentationID = E.ID
                             AND __sp.Collection = \'%1$s\'
                             AND __spl.ListType = \'%2$s\'
                             AND __spl.ListClass = \'%3$s\'
                             AND __sp.`Order` IS NOT NULL
                             AND __sp.`Order` > __cat.SessionCount
                     )',
                    SummitSelectedPresentation::CollectionSelected,
                    SummitSelectedPresentationList::Group,
                    SummitSelectedPresentationList::Session
                ),
                'false' => SQLSwitchFilterMapping::NoRestriction,
            ]),
            'has_rejected_presentations' => new SQLSwitchFilterMapping([
                // rejected = not published and absent from every Group/Session list,
                // the order playing no part, as in the phase-1 mapping
                'true' => sprintf(
                    'E.Published = 0 AND NOT EXISTS (
                         SELECT 1
                         FROM SummitSelectedPresentation __sp
                         INNER JOIN SummitSelectedPresentationList __spl ON __spl.ID = __sp.SummitSelectedPresentationListID
                         WHERE __sp.PresentationID = E.ID
                             AND __sp.Collection = \'%1$s\'
                             AND __spl.ListType = \'%2$s\'
                             AND __spl.ListClass = \'%3$s\'
                     )',
                    SummitSelectedPresentation::CollectionSelected,
                    SummitSelectedPresentationList::Group,
                    SummitSelectedPresentationList::Session
                ),
                'false' => SQLSwitchFilterMapping::NoRestriction,
            ]),
        ];
    }
}
