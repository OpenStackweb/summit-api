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

use App\Repositories\Summit\DoctrineMemberRepository;
use App\Repositories\Summit\DoctrineSpeakerRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use utils\Filter;
use utils\FilterElement;

/**
 * Class ActivitiesCountFilterMappingsTest
 *
 * Unit tests for the phase-2 filter mappings of the speakers/submitters activities count.
 * The raw SQL mappings they are built from (SQLRawFilterMapping, SQLSwitchFilterMapping)
 * come from fntechgit/base-api-utils-lv and are tested there. Nothing here touches the
 * database; the application is booted only because Filter::toRawSQL logs through a facade.
 */
class ActivitiesCountFilterMappingsTest extends TestCase
{
    // -----------------------------------------------------------------
    // Filter::toRawSQL over the activities count mappings
    // -----------------------------------------------------------------

    private function activitiesCountSQL(Filter $filter, string $repository_class = DoctrineSpeakerRepository::class): array
    {
        $sql = $filter->toRawSQL($this->getMappings($repository_class, 'getActivitiesCountFilterMappings'));

        return [$sql, $filter->getSQLBindings()];
    }

    private function filterOf(...$conditions): Filter
    {
        $filter = new Filter();
        foreach ($conditions as $condition) {
            $filter->addFilterCondition($condition);
        }
        return $filter;
    }

    public function testAPersonLevelFilterYieldsNoPresentationCondition(): void
    {
        [$sql, $bindings] = $this->activitiesCountSQL(
            $this->filterOf(FilterElement::makeEqual('id', '123'))
        );

        $this->assertEmpty($sql, 'id has no phase-2 mapping, so it must not restrict the count');
        $this->assertEmpty($bindings);
    }

    public function testCombinedFiltersAreAnded(): void
    {
        [$sql, $bindings] = $this->activitiesCountSQL(
            $this->filterOf(
                FilterElement::makeEqual('has_published_presentations', 'true'),
                FilterElement::makeEqual('presentations_track_id', '5')
            )
        );

        $this->assertStringContainsString('E.Published = 1', $sql);
        $this->assertStringContainsString('E.CategoryID = :param_1', $sql);
        $this->assertStringContainsString(') AND (', $sql);
        $this->assertEquals(['param_1' => '5'], $bindings);
    }

    public function testAPersonLevelFilterDoesNotStopTheOthersFromScoping(): void
    {
        [$sql] = $this->activitiesCountSQL(
            $this->filterOf(
                FilterElement::makeEqual('id', '123'),
                FilterElement::makeEqual('presentations_track_id', '5')
            )
        );

        $this->assertStringContainsString('E.CategoryID = :param_1', $sql);
    }

    public function testAnOrGroupOfTwoMappedFieldsKeepsEveryBranch(): void
    {
        [$sql, $bindings] = $this->activitiesCountSQL(
            $this->filterOf([
                FilterElement::makeEqual('presentations_track_id', '5'),
                FilterElement::makeEqual('presentations_type_id', '7'),
            ])
        );

        $this->assertEquals('(E.CategoryID = :param_1 OR E.TypeID = :param_2)', $sql);
        $this->assertEquals(['param_1' => '5', 'param_2' => '7'], $bindings);
    }

    public function testEveryReturnedBindingHasItsPlaceholderInTheStatement(): void
    {
        [$sql, $bindings] = $this->activitiesCountSQL(
            $this->filterOf(
                FilterElement::makeEqual(
                    'presentations_track_id',
                    ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11'],
                    'OR'
                ),
                FilterElement::makeEqual('presentations_type_id', '7')
            )
        );

        $this->assertCount(12, $bindings);
        foreach (array_keys($bindings) as $name) {
            $this->assertMatchesRegularExpression(
                '/:' . preg_quote($name, '/') . '\b/',
                $sql,
                sprintf('binding "%s" has no placeholder in the statement', $name)
            );
        }
    }

    public function testSelectionStatusConditionsUseTheSelectedListSemantics(): void
    {
        [$accepted] = $this->activitiesCountSQL(
            $this->filterOf(FilterElement::makeEqual('has_accepted_presentations', 'true'))
        );
        $this->assertStringContainsString('__sp.`Order` <= __cat.SessionCount', $accepted);
        $this->assertStringContainsString("__sp.Collection = 'selected'", $accepted);
        $this->assertStringContainsString("__spl.ListType = 'Group'", $accepted);
        $this->assertStringContainsString("__spl.ListClass = 'Session'", $accepted);
        $this->assertStringContainsString('OR E.Published = 1', $accepted);

        [$alternate] = $this->activitiesCountSQL(
            $this->filterOf(FilterElement::makeEqual('has_alternate_presentations', 'true'))
        );
        $this->assertStringContainsString('__sp.`Order` > __cat.SessionCount', $alternate);
        $this->assertStringNotContainsString('Published', $alternate);

        [$rejected] = $this->activitiesCountSQL(
            $this->filterOf(FilterElement::makeEqual('has_rejected_presentations', 'true'))
        );
        $this->assertStringContainsString('E.Published = 0', $rejected);
        $this->assertStringContainsString('AND NOT EXISTS', $rejected);
        // the rejected mapping ignores the order, it only asks for absence from the list
        $this->assertStringNotContainsString('SessionCount', $rejected);
    }

    public function testPendingConditionCopiesThePhaseOneSemantics(): void
    {
        [$pending] = $this->activitiesCountSQL(
            $this->filterOf(FilterElement::makeEqual('has_pending_presentations', 'true'))
        );

        $this->assertStringContainsString('E.Published = 0', $pending);
        // not received: unfinished, or finished with a status other than Received
        $this->assertStringContainsString(
            "(P.Progress != 5 OR P.Status IS NULL OR P.Status != 'Received')",
            $pending
        );
        // absent from every Group/Session list; unlike rejected the phase-1 subquery
        // does not look at the list Collection, so this one must not either
        $this->assertStringContainsString('AND NOT EXISTS', $pending);
        $this->assertStringContainsString("__spl.ListType = 'Group'", $pending);
        $this->assertStringContainsString("__spl.ListClass = 'Session'", $pending);
        $this->assertStringNotContainsString('Collection', $pending);
        $this->assertStringNotContainsString('SessionCount', $pending);

        [$not_pending] = $this->activitiesCountSQL(
            $this->filterOf(FilterElement::makeEqual('has_pending_presentations', 'false'))
        );
        $this->assertStringContainsString('1 = 1', $not_pending);
    }

    public function testMediaUploadConditionJoinsTheParentMaterialTable(): void
    {
        [$sql] = $this->activitiesCountSQL(
            $this->filterOf(FilterElement::makeEqual('has_media_upload_with_type', '11'))
        );

        // PresentationMediaUpload is a JOINED subclass: PresentationID lives on the parent
        $this->assertStringContainsString('INNER JOIN PresentationMaterial __mat ON __mat.ID = __mu.ID', $sql);
        $this->assertStringContainsString('__mat.PresentationID = E.ID', $sql);
        $this->assertStringContainsString('__mu.SummitMediaUploadTypeID = :param_1', $sql);
    }

    // -----------------------------------------------------------------
    // buildActivitiesCountFilter - the entry point both repositories share
    // -----------------------------------------------------------------

    private function buildFor(?Filter $filter, string $repository_class = DoctrineSpeakerRepository::class): array
    {
        return $this->invokeOnRepository($repository_class, 'buildActivitiesCountFilter', $filter, 73);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildWithoutAFilterOnlyBindsTheSummit(string $repository_class): void
    {
        [$extra_filters, $bindings] = $this->buildFor(null, $repository_class);

        $this->assertEmpty($extra_filters);
        $this->assertEquals(['summit_id' => 73], $bindings);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildWithOnlyPersonLevelFiltersAddsNothing(string $repository_class): void
    {
        [$extra_filters, $bindings] = $this->buildFor(
            $this->filterOf(
                FilterElement::makeEqual('id', '123'),
                FilterElement::makeEqual('first_name', 'Sebastian')
            ),
            $repository_class
        );

        $this->assertEmpty($extra_filters);
        $this->assertEquals(['summit_id' => 73], $bindings);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildAppendsTheFragmentAndKeepsTheSummitBinding(string $repository_class): void
    {
        [$extra_filters, $bindings] = $this->buildFor(
            $this->filterOf(
                FilterElement::makeEqual('presentations_track_id', '5'),
                FilterElement::makeEqual('has_published_presentations', 'true')
            ),
            $repository_class
        );

        $this->assertStringStartsWith(' AND (', $extra_filters);
        $this->assertStringContainsString('E.CategoryID = :param_1', $extra_filters);
        $this->assertStringContainsString('E.Published = 1', $extra_filters);
        $this->assertEquals(['summit_id' => 73, 'param_1' => '5'], $bindings);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildOrsTheTrueSelectionStatusFlagsAndKeepsFalseNeutral(string $repository_class): void
    {
        // The selection-status filters are read per person in phase 1 ("has at
        // least one accepted presentation"), so AND-ing e.g. accepted==true and
        // rejected==true in phase 2 would demand a single row with both statuses at
        // once -- impossible. They must be OR'd among themselves instead, with the
        // == false side staying neutral (dropped, not turned into an OR branch).
        [$extra_filters] = $this->buildFor(
            $this->filterOf(
                FilterElement::makeEqual('has_rejected_presentations', 'true'),
                FilterElement::makeEqual('has_accepted_presentations', 'true'),
                FilterElement::makeEqual('has_alternate_presentations', 'false')
            ),
            $repository_class
        );

        $this->assertStringContainsString('E.Published = 0 AND NOT EXISTS', $extra_filters);
        $this->assertStringContainsString('E.Published = 1', $extra_filters);
        $this->assertStringContainsString(') OR (', $extra_filters, 'the true flags must be OR\'d together');
        // the alternate==false branch must not appear as a bare "1 = 1" clause of its own
        $this->assertStringNotContainsString('OR (1 = 1)', $extra_filters);
        $this->assertStringNotContainsString('(1 = 1) OR', $extra_filters);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildOrsPendingWithTheOtherTrueSelectionStatusFlags(string $repository_class): void
    {
        // pending is a selection status too: "Pending & Accepted" in phase 1 asks for a
        // person with one presentation of each, which no single row can be
        [$extra_filters] = $this->buildFor(
            $this->filterOf(
                FilterElement::makeEqual('has_pending_presentations', 'true'),
                FilterElement::makeEqual('has_accepted_presentations', 'true')
            ),
            $repository_class
        );

        $this->assertStringContainsString("P.Status != 'Received'", $extra_filters);
        $this->assertStringContainsString('OR E.Published = 1', $extra_filters);
        $this->assertStringContainsString(') OR (', $extra_filters, 'the true flags must be OR\'d together');
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildOrsPublishedWithThePendingAndRejectedFlags(string $repository_class): void
    {
        // summit-admin sends "Selection Status = Published" and "Pending Submissions = Yes"
        // as two independent flags. Pending and rejected require E.Published = 0, so
        // AND-ing them with E.Published = 1 would never match a row.
        foreach (['has_pending_presentations', 'has_rejected_presentations'] as $status) {
            [$extra_filters] = $this->buildFor(
                $this->filterOf(
                    FilterElement::makeEqual('has_published_presentations', 'true'),
                    FilterElement::makeEqual($status, 'true')
                ),
                $repository_class
            );

            $this->assertStringContainsString('E.Published = 1', $extra_filters, $status);
            $this->assertStringContainsString('E.Published = 0', $extra_filters, $status);
            $this->assertStringContainsString(') OR (', $extra_filters, $status . ': the true flags must be OR\'d together');
        }
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildStillAndsPublishedWithThePresentationLevelFilters(string $repository_class): void
    {
        [$extra_filters, $bindings] = $this->buildFor(
            $this->filterOf(
                FilterElement::makeEqual('has_published_presentations', 'true'),
                FilterElement::makeEqual('presentations_track_id', '5')
            ),
            $repository_class
        );

        $this->assertStringContainsString('E.Published = 1', $extra_filters);
        $this->assertStringContainsString('E.CategoryID = :param_1', $extra_filters);
        $this->assertEquals('5', $bindings['param_1']);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildOrsAGroupOfStatusesWithAStandaloneStatus(string $repository_class): void
    {
        // summit-admin: Selection Status = Accepted + Alternate goes out as one OR group,
        // Has Pending Submissions = Yes as a separate value. Phase 1 reads every status
        // per person, so the group is not a stricter condition than a standalone status:
        // AND-ing (accepted OR alternate) with pending demands a presentation that is
        // selected and pending at once, which no row is.
        [$extra_filters, $bindings] = $this->buildFor(
            $this->filterOf(
                [
                    FilterElement::makeEqual('has_accepted_presentations', 'true'),
                    FilterElement::makeEqual('has_alternate_presentations', 'true'),
                ],
                FilterElement::makeEqual('has_pending_presentations', 'true')
            ),
            $repository_class
        );

        $this->assertStringStartsWith(' AND (', $extra_filters);
        $this->assertStringContainsString('E.Published = 1', $extra_filters, 'accepted');
        $this->assertStringContainsString('__sp.`Order` > __cat.SessionCount', $extra_filters, 'alternate');
        $this->assertStringContainsString("P.Status != 'Received'", $extra_filters, 'pending');
        $this->assertEquals(['summit_id' => 73], $bindings);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildKeepsAGroupOfStatusesAsAnOrGroup(string $repository_class): void
    {
        [$extra_filters] = $this->buildFor(
            $this->filterOf(
                [
                    FilterElement::makeEqual('has_accepted_presentations', 'true'),
                    FilterElement::makeEqual('has_rejected_presentations', 'true'),
                ]
            ),
            $repository_class
        );

        $this->assertStringContainsString('E.Published = 1', $extra_filters);
        $this->assertStringContainsString('E.Published = 0 AND NOT EXISTS', $extra_filters);
        $this->assertStringContainsString(') OR (', $extra_filters);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildNarrowsAStatusOredWithAnotherMappedFieldToTheStatus(string $repository_class): void
    {
        // Known limit of phase 2, documented on buildActivitiesCountFilter: summit-admin
        // does not send a status OR'd with another field. The status is pulled into the
        // union and the title branch is dropped, so the group is not rendered whole.
        [$extra_filters, $bindings] = $this->buildFor(
            $this->filterOf(
                FilterElement::makeEqual('id', '1'),
                [
                    FilterElement::makeLike('presentations_title', 'foo'),
                    FilterElement::makeEqual('has_accepted_presentations', 'true'),
                ]
            ),
            $repository_class
        );

        $this->assertStringContainsString('E.Published = 1', $extra_filters);
        $this->assertStringNotContainsString('E.Title', $extra_filters);
        $this->assertEquals(['summit_id' => 73], $bindings);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildNarrowsAStatusOredWithAnUnmappedFieldToTheStatus(string $repository_class): void
    {
        // Same limit with a person-level branch: the group stops restricting by itself,
        // the status it carried is the only thing left.
        [$extra_filters, $bindings] = $this->buildFor(
            $this->filterOf(
                [
                    FilterElement::makeLike('first_name', 'foo'),
                    FilterElement::makeEqual('has_accepted_presentations', 'true'),
                ]
            ),
            $repository_class
        );

        $this->assertStringStartsWith(' AND (', $extra_filters);
        $this->assertStringContainsString('E.Published = 1', $extra_filters);
        $this->assertEquals(['summit_id' => 73], $bindings);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildKeepsTheStatusGroupAndedWithTheRestOfTheFilters(string $repository_class): void
    {
        [$extra_filters, $bindings] = $this->buildFor(
            $this->filterOf(
                FilterElement::makeEqual('has_accepted_presentations', 'true'),
                FilterElement::makeEqual('presentations_track_id', '5')
            ),
            $repository_class
        );

        $this->assertStringContainsString('E.CategoryID = :param_1', $extra_filters);
        $this->assertStringContainsString('E.Published = 1', $extra_filters);
        $this->assertMatchesRegularExpression('/\)\s*AND\s*\(/', $extra_filters);
        $this->assertEquals(['summit_id' => 73, 'param_1' => '5'], $bindings);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildDropsAnOrGroupWithAnUnmappedBranchEntirely(string $repository_class): void
    {
        // "id" has no phase-2 mapping. A branch phase 2 cannot express must stop the
        // whole OR group from restricting the count, not narrow it to the branches it
        // can express -- narrowing would read as "0 Activities" for anyone matched only
        // through the unmapped branch (summit-admin's term search does this on every
        // name match).
        [$extra_filters, $bindings] = $this->buildFor(
            $this->filterOf([
                FilterElement::makeEqual('id', '123'),
                FilterElement::makeEqual('presentations_track_id', '5'),
            ]),
            $repository_class
        );

        $this->assertEmpty($extra_filters);
        $this->assertEquals(['summit_id' => 73], $bindings);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildStillRestrictsAFullyMappedOrGroup(string $repository_class): void
    {
        // Guards the widening from leaking into a group phase 2 CAN fully express.
        [$extra_filters, $bindings] = $this->buildFor(
            $this->filterOf([
                FilterElement::makeEqual('presentations_track_id', '5'),
                FilterElement::makeEqual('presentations_type_id', '7'),
            ]),
            $repository_class
        );

        $this->assertStringContainsString('E.CategoryID = :param_1', $extra_filters);
        $this->assertStringContainsString('E.TypeID = :param_2', $extra_filters);
        $this->assertStringContainsString(' OR ', $extra_filters);
        $this->assertEquals(['summit_id' => 73, 'param_1' => '5', 'param_2' => '7'], $bindings);
    }

    #[DataProvider('repositoryProvider')]
    public function testBuildProducesTheSameFragmentForBothRoles(string $repository_class): void
    {
        // the conditions correlate to the presentation, so both repositories must agree
        [$speakers] = $this->buildFor(
            $this->filterOf(FilterElement::makeEqual('presentations_type_id', '7')),
            DoctrineSpeakerRepository::class
        );
        [$submitters] = $this->buildFor(
            $this->filterOf(FilterElement::makeEqual('presentations_type_id', '7')),
            DoctrineMemberRepository::class
        );

        $this->assertEquals($speakers, $submitters);
    }

    // -----------------------------------------------------------------
    // anti drift guard: phase 1 and phase 2 must know the same filters
    // -----------------------------------------------------------------

    public static function repositoryProvider(): array
    {
        return [
            'speakers'   => [DoctrineSpeakerRepository::class],
            'submitters' => [DoctrineMemberRepository::class],
        ];
    }

    #[DataProvider('repositoryProvider')]
    public function testPhaseTwoKnowsEveryPresentationLevelFilterOfPhaseOne(string $repository_class): void
    {
        $phase_one = array_keys($this->getMappings($repository_class, 'getFilterMappings'));
        $phase_two = array_keys($this->getMappings($repository_class, 'getActivitiesCountFilterMappings'));

        $this->assertNotEmpty($phase_one);

        foreach ($phase_one as $key) {
            if (!$this->looksPresentationLevel($key)) continue;

            $this->assertContains(
                $key,
                $phase_two,
                sprintf(
                    '%s exposes the presentation-level filter "%s" in phase 1 but the ' .
                    'activities count does not scope phase 2 with it, so the count would over-count.',
                    $repository_class,
                    $key
                )
            );
        }
    }

    #[DataProvider('repositoryProvider')]
    public function testEveryPhaseTwoFilterExistsInPhaseOne(string $repository_class): void
    {
        $phase_one = array_keys($this->getMappings($repository_class, 'getFilterMappings'));
        $phase_two = array_keys($this->getMappings($repository_class, 'getActivitiesCountFilterMappings'));

        foreach ($phase_two as $key) {
            $this->assertContains(
                $key,
                $phase_one,
                sprintf('%s has no phase-1 mapping for "%s".', $repository_class, $key)
            );
        }
    }

    #[DataProvider('repositoryProvider')]
    public function testPhaseTwoCarriesNoPersonLevelFilter(string $repository_class): void
    {
        $phase_two = array_keys($this->getMappings($repository_class, 'getActivitiesCountFilterMappings'));

        foreach ($phase_two as $key) {
            $this->assertTrue(
                $this->looksPresentationLevel($key),
                sprintf(
                    '"%s" is not a presentation-level filter: scoping phase 2 with it would ' .
                    'count fewer presentations than the people phase 1 matched.',
                    $key
                )
            );
        }
    }

    /**
     * A filter name that phase 1 resolves through a presentation, and that therefore has
     * to scope phase 2 as well.
     */
    private function looksPresentationLevel(string $key): bool
    {
        if (str_starts_with($key, 'presentations_')) return true;
        if (str_starts_with($key, 'has_') && str_ends_with($key, '_presentations')) return true;
        if (str_contains($key, 'media_upload')) return true;
        return false;
    }

    /**
     * The trait's methods touch no $this beyond each other, so they can be called on an
     * instance built without its constructor -- no entity manager needed.
     */
    private function invokeOnRepository(string $repository_class, string $method, ...$args): array
    {
        $reflection = new \ReflectionClass($repository_class);
        $instance = $reflection->newInstanceWithoutConstructor();
        $m = $reflection->getMethod($method);
        $m->setAccessible(true);

        return $m->invoke($instance, ...$args);
    }

    private function getMappings(string $repository_class, string $method): array
    {
        return $this->invokeOnRepository($repository_class, $method, null);
    }
}
