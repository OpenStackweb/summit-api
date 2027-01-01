<?php namespace App\Repositories\Summit;
/**
 * Copyright 2016 OpenStack Foundation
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

use utils\DoctrineInFilterMapping;
use utils\DoctrineNotInFilterMapping;
use App\Models\Foundation\Main\IGroup;
use App\Models\Foundation\Summit\IPublishableEvent;
use App\Models\Foundation\Summit\SelectionPlan;
use App\Repositories\SilverStripeDoctrineRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Illuminate\Support\Facades\Log;
use models\main\Tag;
use models\summit\IOrderConstants;
use models\summit\ISummitCategoryChangeStatus;
use models\summit\ISummitEventRepository;
use models\summit\RSVP;
use models\summit\SummitEventAttendanceMetric;
use models\summit\Presentation;
use models\summit\PresentationAttendeeVote;
use models\summit\PresentationType;
use models\summit\Summit;
use models\summit\SummitEvent;
use models\summit\SummitGroupEvent;
use models\summit\SummitSelectedPresentation;
use models\summit\SummitSelectedPresentationList;
use models\utils\SilverstripeBaseModel;
use utils\DoctrineCaseFilterMapping;
use utils\DoctrineCollectionFieldsFilterMapping;
use utils\DoctrineFilterMapping;
use utils\DoctrineHavingFilterMapping;
use utils\DoctrineInstanceOfFilterMapping;
use utils\DoctrineJoinFilterMapping;
use utils\DoctrineSwitchFilterMapping;
use utils\Filter;
use utils\Order;
use utils\PagingInfo;
use utils\PagingResponse;

/**
 * Class DoctrineSummitEventRepository
 * @package App\Repositories\Summit
 */
final class DoctrineSummitEventRepository
    extends SilverStripeDoctrineRepository
    implements ISummitEventRepository
{

    private static $forbidden_classes = [
        SummitGroupEvent::ClassName,
    ];

    /**
     * Event duration in seconds: computed from the dates when both are set,
     * otherwise the stored duration. Shared by the duration filter and order.
     */
    private const DurationSQL = <<<SQL
CASE WHEN e.start_date is NULL OR e.end_date IS NULL THEN e.duration
ELSE TIMESTAMPDIFF(SECOND, e.start_date, e.end_date) END
SQL;

    private function ensureJoin(QueryBuilder $qb, string $alias): void
    {
        if (\in_array($alias, $qb->getAllAliases(), true)) return;

        [$path, $type, $deps] = $this->joinCatalog[$alias] ?? [null, null, []];
        foreach ($deps as $dep) $this->ensureJoin($qb, $dep);

        if ($type === 'join') $qb->join($path, $alias);
        else                  $qb->leftJoin($path, $alias);
    }

    protected function getFilterMappings()
    {
        $args = func_get_args();
        $filter = count($args) > 0 ? $args[0] : null;

        $current_track_id = 0;
        $current_member_id = 0;

        if (!is_null($filter)) {
            // check for dependant filtering
            $track_id_filter = $filter->getUniqueFilter('track_id');
            if (!is_null($track_id_filter)) {
                $current_track_id = intval($track_id_filter->getValue());
            }
            $current_member_id_filter = $filter->getUniqueFilter('current_member_id');
            if (!is_null($current_member_id_filter)) {
                $current_member_id = intval($current_member_id_filter->getValue());
            }
        }

        return [
            'id' => new DoctrineInFilterMapping('e.id'),
            'not_id' => new DoctrineNotInFilterMapping('e.id'),
            'title' => 'e.title:json_string',
            'streaming_url' => 'e.streaming_url:json_string',
            'streaming_type' => 'e.streaming_type:json_string',
            'meeting_url' => 'e.meeting_url:json_string',
            'etherpad_link' => 'e.etherpad_link:json_string',
            'abstract' => 'e.abstract:json_string',
            'level' => 'e.level:json_string',
            'status' => 'p.status:json_string',
            'progress' => 'p.progress:json_int',
            'start_date' => 'e.start_date:datetime_epoch',
            'end_date' => 'e.end_date:datetime_epoch',
            'created'           => sprintf('e.created:datetime_epoch|%s', SilverstripeBaseModel::DefaultTimeZone),
            'last_edited'       => sprintf('e.last_edited:datetime_epoch|%s', SilverstripeBaseModel::DefaultTimeZone),
            'social_summary' => 'e.social_summary:json_string',
            'published' =>  Filter::buildBooleanField('e.published'),
            'submission_status' => new DoctrineSwitchFilterMapping
            (
                [
                    'Accepted' => new DoctrineCaseFilterMapping(
                        'Accepted',
                        "p.status = 'Received' AND e.published = 1"
                    ),
                    'Received' => new DoctrineCaseFilterMapping(
                        'Received',
                        "p.status = 'Received' AND e.published = 0"
                    ),
                    'NonReceived' => new DoctrineCaseFilterMapping(
                        'NonReceived',
                        "p.status is null"
                    )
                ]
            ),
            'class_name' => new DoctrineInstanceOfFilterMapping(
                "e",
                [
                    SummitEvent::ClassName => SummitEvent::class,
                    Presentation::ClassName => Presentation::class,
                ]
            ),
            'review_status' => 'REVIEW_STATUS(e.id)',
            'submission_source' => 'e.submission_source:json_string',
            'rsvp_type' => 'e.rsvp_type:json_string',
            'occupancy' => 'e.occupancy:json_string',
            'summit_id' =>  "s.id",
            'tags' => "t.tag",
            'is_chair_visible' => Filter::buildBooleanField("c.chair_visible"),
            'is_voting_visible' => Filter::buildBooleanField("c.voting_visible"),
            'track_id' => "c.id",
            'event_type_id' => "et.id :operator :value",
            'type_allows_publishing_dates' => Filter::buildBooleanField('et.allows_publishing_dates'),
            'type_allows_location' =>  Filter::buildBooleanField('et.allows_location'),
            'type_show_always_on_schedule' => Filter::buildBooleanField('et.show_always_on_schedule'),
            'type_allows_attendee_vote' =>  Filter::buildBooleanField('et2.allow_attendee_vote'),
            'type_allows_custom_ordering' =>  Filter::buildBooleanField('et2.allow_custom_ordering'),
            'track_group_id' => "cg.id",
            'selection_plan_id' => 'selp.id',
            'location_id' => 'l.id',
            'speaker' => new DoctrineFilterMapping
            (
                "( concat(sp.first_name, ' ', sp.last_name) :operator :value " .
                "OR concat(spm.first_name, ' ', spm.last_name) :operator :value " .
                "OR concat(spmm.first_name, ' ', spmm.last_name) :operator :value " .
                "OR sp.first_name :operator :value " .
                "OR sp.last_name :operator :value " .
                "OR spm.first_name :operator :value " .
                "OR spm.last_name :operator :value " .
                "OR spmm.first_name :operator :value " .
                "OR spmm.last_name :operator :value) "
            ),
            'speaker_email' => new DoctrineFilterMapping
            (
                "(sprr.email :operator :value OR spmm.email :operator :value OR spmm2.email :operator :value OR sprr2.email :operator :value)"
            ),
            'speaker_title' => new DoctrineFilterMapping
            (
                "(sp.title :operator :value OR spm.title :operator :value)"
            ),
            'speaker_company' => new DoctrineFilterMapping
            (
                "(sp.company :operator :value OR spm.company :operator :value)"
            ),
            'speaker_id' => new DoctrineFilterMapping
            (
                "(sp.id :operator :value OR spm.id :operator :value)"
            ),
            'sponsor_id' => 'sprs.id',
            'sponsor' => "sprs.name",
            /*
            * The :i suffix is used to have Doctrine replace it with the current subquery index in order to avoid alias
            * duplications when there is more than one subquery of the same kind.
            */
            'has_media_upload_with_type' => new DoctrineFilterMapping(
                'EXISTS (
                    SELECT pm1:i.id
                    FROM models\summit\PresentationMediaUpload pm1:i
                    JOIN pm1:i.media_upload_type mut1:i
                    JOIN pm1:i.presentation p3:i
                    WHERE p3:i.id = p.id AND mut1:i.id :operator :value
                )'
            ),
            'has_not_media_upload_with_type' => new DoctrineFilterMapping(
                'NOT EXISTS (
                    SELECT pm2:i.id
                    FROM models\summit\PresentationMediaUpload pm2:i
                    JOIN pm2:i.media_upload_type mut2:i
                    JOIN pm2:i.presentation p4:i
                    WHERE p4:i.id = p.id AND mut2:i.id :operator :value
                )'
            ),

            'created_by_fullname' => new DoctrineFilterMapping
            (
                "concat(cb.first_name, ' ', cb.last_name) :operator :value "
            ),
            'created_by_email' => 'cb.email',
            'created_by_company' => 'cb.company',
            'presentation_attendee_vote_date' => 'av.created:datetime_epoch|' . SilverstripeBaseModel::DefaultTimeZone,
            'votes_count' => new DoctrineHavingFilterMapping("", "av.presentation", "count(av.id) :operator :value"),
            'speakers_count' => "SIZE(p.speakers) :operator :value",
            'duration' => Filter::buildIntField(self::DurationSQL),
            'selection_status' => new DoctrineSwitchFilterMapping([
                    'pending' => new DoctrineCaseFilterMapping(
                        "pending",
                        "selp is null OR selp.selection_begin_date is null OR selp.selection_begin_date > UTC_TIMESTAMP()"
                    ),
                    'selected' => new DoctrineCaseFilterMapping(
                        'selected',
                        "ssp.order is not null and sspl.list_type = 'Group' and sspl.category = e.category"
                    ),
                    'accepted' => new DoctrineCaseFilterMapping(
                        'accepted',
                        "(ssp.order is not null and ssp.order <= c.session_count and sspl.list_type = 'Group' and sspl.list_class = 'Session' and sspl.category = e.category) OR e.published = 1"
                    ),
                    'rejected' => new DoctrineCaseFilterMapping(
                        'rejected',
                        sprintf('selp is not null AND  selp.selection_begin_date is not null AND selp.selection_begin_date <= UTC_TIMESTAMP() AND e.published = 0 AND NOT EXISTS (
                                            SELECT ___sp31.id
                                            FROM models\summit\SummitSelectedPresentation ___sp31
                                            JOIN ___sp31.presentation ___p31
                                            JOIN ___sp31.list ___spl31 WITH ___spl31.list_type = \'%2$s\' AND ___spl31.list_class = \'%3$s\'
                                            WHERE ___p31.id = e.id
                                            AND ___sp31.collection = \'%1$s\'
                                        )',
                            SummitSelectedPresentation::CollectionSelected,
                            SummitSelectedPresentationList::Group,
                            SummitSelectedPresentationList::Session
                        )
                    ),
                    'alternate' => new DoctrineCaseFilterMapping(
                        'alternate',
                        "ssp.order is not null and ssp.order > c.session_count and sspl.list_type = 'Group' and sspl.list_class = 'Session' and sspl.category = e.category"
                    ),
                    'lightning-accepted' => new DoctrineCaseFilterMapping(
                        'lightning-accepted',
                        "ssp.order is not null and ssp.order <= c.lightning_count and sspl.list_type = 'Group' and sspl.list_class = 'Lightning' and sspl.category = e.category"
                    ),
                    'lightning-alternate' => new DoctrineCaseFilterMapping(
                        'lightning-alternate',
                        "ssp.order is not null and ssp.order > c.lightning_count and sspl.list_type = 'Group' and sspl.list_class = 'Lightning' and sspl.category = e.category"
                    ),
                ],

            ),
            'track_chairs_status' => new DoctrineSwitchFilterMapping
            (
                [
                    'voted' => new DoctrineCaseFilterMapping(
                        'voted',
                        "exists (select ssp1 from models\summit\SummitSelectedPresentation ssp1 inner join ssp1.presentation p1 where p1.id = p.id)"
                    ),
                    'untouched' => new DoctrineCaseFilterMapping(
                        'untouched',
                        "not exists (select ssp1 from models\summit\SummitSelectedPresentation ssp1 inner join ssp1.presentation p1 where p1.id = p.id)"
                    ),
                    'team_selected' => new DoctrineCaseFilterMapping(
                        'team_selected',
                        "sspl.list_type = 'Group' and sspl.list_class = 'Session' and ssp.collection= 'selected'"
                    ),
                    'selected' => new DoctrineCaseFilterMapping(
                        'selected',
                        "sspl.list_type = 'Individual' and sspl.list_class = 'Session' and ssp.collection = 'selected' and ssp_member.id = " . $current_member_id
                    ),
                    'maybe' => new DoctrineCaseFilterMapping(
                        'maybe',
                        "sspl.list_type = 'Individual' and sspl.list_class = 'Session' and ssp.collection = 'maybe' and ssp_member.id = " . $current_member_id
                    ),
                    'pass' => new DoctrineCaseFilterMapping(
                        'selected',
                        "sspl.list_type = 'Individual' and sspl.list_class = 'Session' and ssp.collection = 'pass' and ssp_member.id = " . $current_member_id
                    ),
                ]
            ),
            'viewed_status' => new DoctrineSwitchFilterMapping
            (
                [
                    'seen' => new DoctrineCaseFilterMapping(
                        'seen',
                        sprintf("exists (select vw1 from models\summit\PresentationTrackChairView vw1 inner join vw1.presentation p1 join vw1.viewer v1 where p1.id = p.id and v1.id = %s)", $current_member_id)
                    ),
                    'unseen' => new DoctrineCaseFilterMapping(
                        'unseen',
                        sprintf("not exists (select vw1 from models\summit\PresentationTrackChairView vw1 inner join vw1.presentation p1 join vw1.viewer v1 where p1.id = p.id and v1.id = %s)", $current_member_id)
                    ),
                    'moved' => new DoctrineCaseFilterMapping(
                        'moved',
                        sprintf
                        (
                            "not exists
                            (
                                select vw1 from models\summit\PresentationTrackChairView vw1
                                inner join vw1.presentation p1 join vw1.viewer v1 where p1.id = p.id and v1.id = %s
                            )
                            and exists
                            (
                                select cch from models\summit\SummitCategoryChange cch
                                inner join cch.presentation p2
                                inner join cch.new_category nc
                                where p2.id = p.id and
                                cch.status = %s and
                                nc.id = %s
                            ) ",
                            $current_member_id,
                            ISummitCategoryChangeStatus::Approved,
                            $current_track_id
                        )
                    ),
                ]
            ),
            'actions' => new DoctrineCollectionFieldsFilterMapping
            (
                'p.actions',
                "a",
                [
                    "type" => 'at',
                ],
                [
                    'type_id' => 'at.id',
                    'is_completed' => 'a.is_completed'
                ]
            ),
        ];

    }

    /**
     * @return array
     */
    protected function getOrderMappings()
    {
        return [
            'id' => 'e.id',
            'title' => 'e.title',
            'start_date' => 'e.start_date',
            'end_date' => 'e.end_date',
            'created' => 'e.created',
            'last_edited' => 'e.last_edited',
            'custom_order' => 'p.custom_order',
            'duration' => self::DurationSQL,
            'page_random' => 'RAND()',
            'random' => 'RAND()',
            'level' => <<<SQL
COALESCE(LOWER(e.level), '')
SQL,
            'etherpad_link' => <<<SQL
COALESCE(LOWER(e.etherpad_link), '')
SQL,
            'streaming_url' => <<<SQL
COALESCE(LOWER(e.streaming_url), '')
SQL,
            'streaming_type' => <<<SQL
COALESCE(LOWER(e.streaming_type), '')
SQL,
            'meeting_url' => <<<SQL
COALESCE(LOWER(e.meeting_url), '')
SQL,
            'published_date' => 'e.published_date',
            'is_published' => 'e.is_published',
            'review_status' => 'REVIEW_STATUS(e.id)',
            'submission_source' => 'e.submission_source',
            'submission_status' => <<<SQL
    CASE
    WHEN p.status = 'Received' AND e.published = 1 THEN 'Accepted'
    WHEN p.status = 'Received' AND e.published = 0 THEN 'Received'
    WHEN p.status is null THEN 'NonReceived'
    ELSE 'NonReceived'
    END
SQL,
            'occupancy' => <<<SQL
    CASE
    WHEN e.occupancy = 'EMPTY'  THEN 1
    WHEN e.occupancy = '25%'  THEN 2
    WHEN e.occupancy = '50%'  THEN 3
    WHEN e.occupancy = '75%'  THEN 4
    WHEN e.occupancy = 'FULL'  THEN 5
    WHEN e.occupancy = 'OVERFLOW'  THEN 6
    ELSE 0
    END
SQL,
            // deps from joins
            'track' => 'c.title',
            'selection_plan' => 'selp.name',
            'trackchairsel' => 'ssp.order',
            'votes_count' => 'COUNT(av.id)',
            'speakers_count' => 'COUNT(DISTINCT(sp.id))',
            'speaker_company' => "sp.company",
            'created_by_company' => 'cb.company',
            'created_by_fullname' => "concat(cb.first_name, ' ', cb.last_name)",
            'created_by_email' => 'cb.email',
            'actions' => 'HIDDEN_COMPLETED_ACTIONS_COUNT',
            'sponsor' => 'sprs.name',
            'location' => <<<SQL
COALESCE(LOWER(l.name), '')
SQL,

            'event_type' => 'et.type',
            'type' => 'et.type',
            'tags' => <<<SQL
    LOWER(t.tag)
SQL,

            'selection_status' => <<<SQL
    CASE
    WHEN p is null THEN ''
    WHEN selp is null OR selp.selection_begin_date is null OR selp.selection_begin_date > UTC_TIMESTAMP() THEN 'pending'
    WHEN e.published = 1 OR EXISTS (
                                            SELECT ___sp331.id
                                            FROM models\summit\SummitSelectedPresentation ___sp331
                                            JOIN ___sp331.presentation ___p331
                                            JOIN ___p331.category ___pc331
                                            JOIN ___sp331.list ___spl331 WITH ___spl331.list_type = 'Group' AND ___spl331.list_class = 'Session'
                                            WHERE
                                            ___p331.id = e.id
                                            AND ___sp331.collection = 'selected'
                                            AND ___sp331.order <= ___pc331.session_count
                                   )  THEN 'accepted'
    WHEN e.published = 0 AND NOT EXISTS (
                                            SELECT ___sp332.id
                                            FROM models\summit\SummitSelectedPresentation ___sp332
                                            JOIN ___sp332.presentation ___p332
                                            JOIN ___sp332.list ___spl332 WITH ___spl332.list_type = 'Group' AND ___spl332.list_class = 'Session'
                                            WHERE ___p332.id = e.id
                                            AND ___sp332.collection = 'selected'
                                        ) THEN 'rejected'
    WHEN
     EXISTS (
                                            SELECT ___sp333.id
                                            FROM models\summit\SummitSelectedPresentation ___sp333
                                            JOIN ___sp333.presentation ___p333
                                            JOIN ___p333.category ___pc333
                                            JOIN ___sp333.list ___spl333 WITH ___spl333.list_type = 'Group' AND ___spl333.list_class = 'Session'
                                            WHERE
                                            ___p333.id = e.id
                                            AND ___sp333.collection = 'selected'
                                            AND ___sp333.order > ___pc333.session_count
                                   ) THEN 'alternate'
    ELSE 'pending'
END
SQL,


        ];
    }

    private array $joinCatalog = [
        't' => ['e.tags', 'leftJoin', []],
        'c' => ['e.category', 'join', []],
        'cg' => ['c.groups', 'leftJoin', ['c']],
        'cb' => ['e.created_by', 'leftJoin', []],
        'a' =>  ['p.actions', 'leftJoin', []],
        'l' => ['e.location', 'leftJoin', []],
        's' => ['e.summit', 'join', []],
        'sprs' => ['e.sponsors', 'leftJoin', []],
        'sp_presentation' => ['p.speakers', 'leftJoin', []],
        'av' => ['p.attendees_votes', 'leftJoin', []],
        'spm' => ['p.moderator', 'leftJoin', []],
        'spmm2' => ['spm.member', 'leftJoin', ['spm']],
        'sprr2' => ['spm.registration_request', 'leftJoin', ['spm']],
        'ssp' => ['p.selected_presentations', 'leftJoin', []],
        'ssp_member' => ['ssp.member', 'leftJoin', ['ssp']],
        'sspl' => ['ssp.list', 'leftJoin', ['ssp']],
        'selp' => ['p.selection_plan', 'leftJoin', []],
        'sp' => ['sp_presentation.speaker', 'leftJoin', ['sp_presentation']],
        'spmm' => ['sp.member', 'leftJoin', ['sp']],
        'sprr' => ['sp.registration_request', 'leftJoin', ['sp']],
        'allowed_at' => ['selp.allowed_presentation_action_types', 'join', ['selp']],
        'allowed_at_type' => ['allowed_at.type', 'join', ['allowed_at']],
    ];

    private function requiredAliases(?Filter $filter, ?Order $order): array
    {
        $need = []; // owner always

        $has = fn(string $f) => $filter?->hasFilter($f) ?? false;
        $ord = fn(string $f) => $order?->hasOrder($f) ?? false;
        $val = fn(string $f) => $filter?->getValue($f)[0] ?? null;

        // --- Filters ---

        if ($has('summit_id')) $need['s'] = true;
        if($has('tags') || $ord('tags')) $need['t'] = true;
        if ($has('is_chair_visible') || $has('is_voting_visible') || $has('track_id') || $ord('track'))
            $need['c'] = true;

        if ($ord("actions") && !$has("actions")) {
            $need['a'] = true;
        }

        if($has("actions")){
            $need['allowed_at_type'] = true;
        }

        if($has('track_group_id'))
            $need['cg'] = true;

        if($has("selection_plan_id") || $ord('selection_plan'))
            $need['selp'] = true;

        if($has("location_id") || $ord('location'))
            $need['l'] = true;

        // speakers

        if($ord('speakers_count') || $ord('speaker_company'))
            $need['sp'] = true;

        if($has("speaker")){
            $need['sp'] = $need['spm'] = $need['spmm'] = true;
        }
        if($has('speaker_email')){
            $need['sprr'] = $need['spmm'] = $need['spmm2'] = $need['sprr2'] = true;
        }
        if($has('speaker_title') || $has('speaker_company') || $has('speaker_id')){
            $need['sp'] = $need['spm']  = true;
        }
        if($has('sponsor') || $has('sponsor_id') || $ord('sponsor')){
            $need['sprs'] = true;
        }

        if($has('created_by_fullname') || $has('created_by_email') || $has('created_by_company')
        || $ord('created_by_company') || $ord('created_by_fullname')  || $ord('created_by_email') ){
            $need['cb'] = true;
        }

        if($has('presentation_attendee_vote_date') || $has('votes_count') || $ord('votes_count'))
            $need['av'] = true;

        if($has("selection_status") || $ord('selection_status')){
            $need['selp'] = $need['ssp'] = $need['sspl'] = $need['c'] = true;
        }

        if($has('track_chairs_status'))
            $need['sspl'] = $need['ssp'] = $need['ssp_member'] = true;

        if($ord('trackchairsel'))
            $need['ssp'] = true;

        return array_keys($need);
    }

    /**
     * @param QueryBuilder $query
     * @return QueryBuilder
     */
    protected function applyExtraJoins(QueryBuilder $query, ?Filter $filter = null, ?Order $order = null)
    {
        foreach ($this->requiredAliases($filter, $order) as $alias) {
            $this->ensureJoin($query, $alias);
        }
        return $query;
    }

    /**
     * @param IPublishableEvent $event
     * @return IPublishableEvent[]
     */
    public function getPublishedOnSameTimeFrame(IPublishableEvent $event): array
    {
        $summit = $event->getSummit();
        $end_date = $event->getEndDate();
        $start_date = $event->getStartDate();

        $query = $this->getEntityManager()->createQueryBuilder()
            ->select("e")
            ->from($this->getBaseEntity(), "e")
            ->join('e.summit', 's', Join::WITH, " s.id = :summit_id")
            ->where('e.published = 1')
            ->andWhere('e.start_date < :end_date')
            ->andWhere('e.end_date > :start_date')
            ->setParameter('summit_id', $summit->getId())
            ->setParameter('start_date', $start_date)
            ->setParameter('end_date', $end_date);

        $idx = 1;
        foreach (self::$forbidden_classes as $forbidden_class) {
            $query = $query
                ->andWhere("not e INSTANCE OF :forbidden_class" . $idx);
            $query->setParameter("forbidden_class" . $idx, $forbidden_class);
            $idx++;
        }

        return $query->getQuery()->getResult();
    }

    /**
     * @return string
     */
    protected function getBaseEntity()
    {
        return SummitEvent::class;
    }

    public function getFastCount(Filter $filter = null, Order $order = null){
        $query  = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('COUNT(DISTINCT e.id)')
            ->from($this->getBaseEntity(), "e")
            ->innerJoin("e.type", "et")
            ->leftJoin(PresentationType::class, 'et2', 'WITH', 'et.id = et2.id')
            ->leftJoin(Presentation::class, 'p', 'WITH', 'e.id = p.id')
            ->distinct(false);

        $query = $this->applyExtraJoins($query, $filter, $order);

        if (!is_null($filter)) {
            $filter->apply2Query($query, $this->getFilterMappings($filter));

            if($filter->hasFilter('actions')) {
                // if actions filter is required, we should do an inner join with the allowed
                // actions of the selection plan of the presentation
                $query = $query->andWhere("allowed_at_type = at");
            }
        }

        $query = $this->applyExtraFilters($query);

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    /**
     * @param QueryBuilder $query
     * @return QueryBuilder
     */
    protected function applyExtraFilters(QueryBuilder $query)
    {
        $can_view_private_events = self::isCurrentMemberOnGroup(IGroup::SummitAdministrators);

        if (!$can_view_private_events) {
            $idx = 1;
            foreach (self::$forbidden_classes as $forbidden_class) {
                $query = $query
                    ->andWhere("not e INSTANCE OF :forbidden_class" . $idx);
                $query->setParameter("forbidden_class" . $idx, $forbidden_class);
                $idx++;
            }
        }

        return $query;
    }

    public function getAllIdsByPage(PagingInfo $paging_info, Filter $filter = null, Order $order = null):array {

        $query  = $this->getEntityManager()
            ->createQueryBuilder()
            ->distinct(true)
            ->select("e.id")
            ->from($this->getBaseEntity(), "e")
            ->innerJoin("e.type", "et")
            ->leftJoin(PresentationType::class, 'et2', 'WITH', 'et.id = et2.id')
            ->leftJoin(Presentation::class, 'p', 'WITH', 'e.id = p.id')
        ;

        $query = $this->applyExtraJoins($query, $filter, $order);

        $query = $this->applyExtraSelects($query, $filter, $order);

        if(!is_null($filter)){
            $filter->apply2Query($query, $this->getFilterMappings($filter));
        }

        $query = $this->applyExtraFilters($query);

        if (!is_null($order)) {
            $order->removeOrder("page_random");
            $order->apply2Query($query, $this->getOrderMappings());
            if (!$order->hasOrder('id')) {
                $query = $query->addOrderBy("e.id", 'ASC');
            }
        } else {
            //default order
            $query = $query->addOrderBy("e.start_date", 'ASC');
            $query = $query->addOrderBy("e.end_date", 'ASC');
            $query = $query->addOrderBy("e.id", 'ASC');
        }

        $query = $query
            ->setFirstResult($paging_info->getOffset())
            ->setMaxResults($paging_info->getPerPage());

        $res = $query->getQuery()->getArrayResult();
        return array_column($res, 'id');
    }
    /**
     * @param PagingInfo $paging_info
     * @param Filter|null $filter
     * @param Order|null $order
     * @return PagingResponse
     */
    public function getAllByPage(PagingInfo $paging_info, Filter $filter = null, Order $order = null)
    {

        $start = time();
        Log::debug("DoctrineSummitEventRepository::getAllByPage");
        $shuffleResults = !is_null($order) && $order->hasOrder("page_random");
        if ($shuffleResults) $order->removeOrder("page_random");
        $total = $this->getFastCount($filter, $order);
        $ids = $this->getAllIdsByPage($paging_info, $filter, $order);
        Log::debug("DoctrineSummitEventRepository::getAllByPage ids", ['ids' => $ids]);
        $query = $this->getEntityManager()->createQueryBuilder()
            ->select('e, p , et, et2, loc, cat')
            ->from($this->getBaseEntity(), "e")
            ->innerJoin("e.type", "et")->addSelect("et")
            ->leftJoin(PresentationType::class, 'et2', 'WITH', 'et.id = et2.id')->addSelect("et2")
            ->leftJoin(Presentation::class, 'p', 'WITH', 'e.id = p.id')->addSelect("p")
            // Fetch-join location so the serializer's $event->getLocation() does not
            // lazy-load per event (one query saved per event on /events listings).
            // Doctrine's JOINED inheritance handles SummitVenueRoom etc. subclasses.
            ->leftJoin('e.location', 'loc')->addSelect('loc')
            // Fetch-join PresentationCategory (track) — was 5 queries per request.
            ->leftJoin('p.category', 'cat')->addSelect('cat')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $ids);



        $rows = $query->getQuery()->getResult();
        $byId = [];
        foreach ($rows as $row) {
            $event = $row instanceof SummitEvent
                ? $row
                : (is_array($row) ? ($row['e'] ?? $row[0] ?? null) : null);

            if ($event instanceof SummitEvent) {
                $byId[$event->getId()] = $event;
            } elseif ($row !== null && !($row instanceof PresentationType)) {
                // null and PresentationType are the extra elements the query's own WITH joins
                // (p, et2) make Doctrine return; any other element is unexpected.
                Log::warning('DoctrineSummitEventRepository::getAllByPage unexpected hydration row', [
                    'type' => is_object($row) ? get_class($row) : gettype($row),
                    'keys' => is_array($row) ? array_keys($row) : null,
                ]);
            }
        }

        $data = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) $data[] = $byId[$id];
        }

        $this->preloadEventRelations($data);

        if ($shuffleResults) shuffle($data);

        $end = time() - $start;
        Log::debug("DoctrineSummitEventRepository::getAllByPage", ['seconds'=>$end]);

        return new PagingResponse
        (
            $total,
            $paging_info->getPerPage(),
            $paging_info->getCurrentPage(),
            $paging_info->getLastPage($total),
            $data
        );

    }

    /**
     * One fetch-join per collection, so each one is initialized for every event at once.
     * @param SummitEvent[] $events
     */
    private function preloadCollections(array $events): void
    {
        $this->fetchJoin(SummitEvent::class, 'allowed_ticket_types', $this->idsOf($events));

        $presentations = array_filter($events, fn(SummitEvent $event) => $event instanceof Presentation);
        $ids = $this->idsOf($presentations);
        $this->fetchJoin(Presentation::class, 'comments', $ids);
        // the answer's question and the action's type are read to filter them by selection plan
        $this->fetchJoin(Presentation::class, 'extra_question_answers', $ids, 'question');
        $this->fetchJoin(Presentation::class, 'actions', $ids, 'type');

        // the selection plan filters answers and actions through matching() on these collections,
        // which runs in memory once they are initialized
        $plan_ids = [];
        foreach ($presentations as $presentation) {
            $plan = $presentation->getSelectionPlan();
            if (!is_null($plan)) $plan_ids[$plan->getId()] = $plan->getId();
        }
        $this->fetchJoin(SelectionPlan::class, 'extra_questions', array_values($plan_ids));
        $this->fetchJoin(SelectionPlan::class, 'allowed_presentation_action_types', array_values($plan_ids));
    }

    private function fetchJoin(string $entity, string $collection, array $ids, ?string $nested = null): void
    {
        if (empty($ids)) return;
        $this->tryPreload($collection, function () use ($entity, $collection, $ids, $nested) {
            $dql = is_null($nested) ?
                sprintf('SELECT e, c FROM %s e LEFT JOIN e.%s c WHERE e.id IN (:ids)', $entity, $collection) :
                sprintf('SELECT e, c, n FROM %s e LEFT JOIN e.%s c LEFT JOIN c.%s n WHERE e.id IN (:ids)', $entity, $collection, $nested);
            $this->getEntityManager()->createQuery($dql)->setParameter('ids', $ids)->getResult();
        });
    }

    /**
     * One GROUP BY per count: the collections behind them can hold hundreds of rows per event, so
     * they are not hydrated just to be counted.
     * @param SummitEvent[] $events
     */
    private function preloadCounts(array $events): void
    {
        $ids = $this->idsOf($events);
        if (empty($ids)) return;
        $em = $this->getEntityManager();

        $this->tryPreload('rsvp counts', function () use ($em, $events, $ids) {
            $rows = $em->createQuery(
                'SELECT IDENTITY(r.event) AS event_id, r.seat_type AS seat_type, COUNT(r.id) AS total FROM ' .
                RSVP::class . ' r WHERE r.event IN (:ids) GROUP BY r.event, r.seat_type'
            )->setParameter('ids', $ids)->getArrayResult();
            $counts = [];
            foreach ($rows as $row) $counts[$row['event_id']][$row['seat_type']] = (int)$row['total'];
            foreach ($events as $event) $event->setPreloadedRSVPSeatTypeCounts($counts[$event->getId()] ?? []);
        });

        $this->tryPreload('total attendance counts', function () use ($em, $events, $ids) {
            $counts = $this->countByEvent(SummitEventAttendanceMetric::class, 'event', $ids);
            foreach ($events as $event) $event->setPreloadedTotalAttendanceCount($counts[$event->getId()] ?? 0);
        });

        $this->tryPreload('current attendance counts', function () use ($events, $ids) {
            $counts = $this->countByEvent(SummitEventAttendanceMetric::class, 'event', $ids, 'c.outgress_date IS NULL');
            $loader = $this->currentAttendanceLoader(array_keys($counts));
            foreach ($events as $event) $event->setPreloadedCurrentAttendance($counts[$event->getId()] ?? 0, $loader);
        });

        $presentations = array_filter($events, fn(SummitEvent $event) => $event instanceof Presentation);
        if (empty($presentations)) return;

        $this->tryPreload('attendee votes counts', function () use ($presentations) {
            $counts = $this->countByEvent(PresentationAttendeeVote::class, 'presentation', $this->idsOf($presentations));
            foreach ($presentations as $presentation) $presentation->setPreloadedAttendeeVotesCount($counts[$presentation->getId()] ?? 0);
        });
    }

    /**
     * Current attendance rows are only needed when the relation is serialized, so they are loaded
     * for the whole list the first time one of its events asks for them.
     * @param int[] $ids events that have current attendance
     * @return \Closure fn(int $event_id): ?array
     */
    private function currentAttendanceLoader(array $ids): \Closure
    {
        $byEvent = null;
        return function (int $event_id) use ($ids, &$byEvent): ?array {
            if (empty($ids)) return [];
            if ($byEvent === null) {
                $this->tryPreload('current attendance', function () use ($ids, &$byEvent) {
                    $metrics = $this->getEntityManager()->createQuery(
                        'SELECT m FROM ' . SummitEventAttendanceMetric::class . ' m ' .
                        'WHERE m.event IN (:ids) AND m.outgress_date IS NULL ORDER BY m.created DESC'
                    )->setParameter('ids', $ids)->getResult();
                    $loaded = [];
                    foreach ($metrics as $metric) $loaded[$metric->getEvent()->getId()][] = $metric;
                    $byEvent = $loaded;
                });
            }
            return $byEvent === null ? null : $byEvent[$event_id] ?? [];
        };
    }

    /**
     * @return array<int,int> event id => number of $entity rows pointing at it through $association
     */
    private function countByEvent(string $entity, string $association, array $ids, ?string $condition = null): array
    {
        $rows = $this->getEntityManager()->createQuery(
            sprintf(
                'SELECT IDENTITY(c.%2$s) AS event_id, COUNT(c.id) AS total FROM %1$s c WHERE c.%2$s IN (:ids)%3$s GROUP BY c.%2$s',
                $entity, $association, is_null($condition) ? '' : ' AND ' . $condition
            )
        )->setParameter('ids', $ids)->getArrayResult();

        return array_map('intval', array_column($rows, 'total', 'event_id'));
    }

    /**
     * A failed preload only costs the per-event queries, so it must not fail the request.
     */
    private function tryPreload(string $what, callable $preload): void
    {
        try {
            $preload();
        } catch (\Exception $ex) {
            Log::warning(sprintf('DoctrineSummitEventRepository::preloadEventRelations %s preload failed', $what), [
                'error' => $ex->getMessage(),
            ]);
        }
    }

    /**
     * @param SummitEvent[] $events
     * @return int[]
     */
    private function idsOf(array $events): array
    {
        return array_values(array_map(fn(SummitEvent $event) => $event->getId(), $events));
    }

    /**
     * Batch-preloads the relations and counts the event serializers read per event (tags, sponsors,
     * allowed ticket types, RSVP and attendance counts, current attendance, and for presentations
     * the selection status, speaker assignment order, materials, comments, extra question answers,
     * actions, attendee votes count and selection plan settings), so serializing N events does not
     * query them N times.
     * @param SummitEvent[] $events
     */
    public function preloadEventRelations(array $events): void
    {
        $this->preloadCollections($events);
        $this->preloadCounts($events);

        $ids = array_map(fn(SummitEvent $event) => $event->getId(), $events);

        // Batch-preload Tag rows for every given event so the serializer's
        // foreach (\$event->getTags()) does not lazy-load the collection per event.
        // SELECT e, t fetch-joins tags onto each SummitEvent.
        if (!empty($ids)) {
            try {
                $this->getEntityManager()->createQuery(
                    'SELECT e, t FROM ' . SummitEvent::class . ' e ' .
                    'LEFT JOIN e.tags t ' .
                    'WHERE e.id IN (:ids)'
                )->setParameter('ids', $ids)->getResult();
            } catch (\Exception $ex) {
                Log::warning('DoctrineSummitEventRepository::preloadEventRelations tags preload failed', [
                    'error' => $ex->getMessage(),
                ]);
            }

            // Same pattern for Sponsors (ManyToMany Company on SummitEvent).
            try {
                $this->getEntityManager()->createQuery(
                    'SELECT e, s FROM ' . SummitEvent::class . ' e ' .
                    'LEFT JOIN e.sponsors s ' .
                    'WHERE e.id IN (:ids)'
                )->setParameter('ids', $ids)->getResult();
            } catch (\Exception $ex) {
                Log::warning('DoctrineSummitEventRepository::preloadEventRelations sponsors preload failed', [
                    'error' => $ex->getMessage(),
                ]);
            }
        }

        // Targeted N+1 preload for Presentation rows in the given set:
        // one DQL query that loads PresentationSpeakerAssignment + PresentationSpeaker + Member.
        // After this, identity-map lookups by the serializer no longer trigger:
        //   - per-speaker Member SELECT (was 56 queries on a typical /events page)
        //   - per-speaker Presentation_Speakers composite-key SELECT (was 19)
        // Net: ~75 queries collapsed into 1, ~216ms DB time saved per request.
        // Only runs when there is at least one Presentation in the given set.
        $presentationIds = [];
        foreach ($events as $event) {
            if ($event instanceof Presentation) $presentationIds[] = $event->getId();
        }
        if (!empty($presentationIds)) {
            try {
                $em = $this->getEntityManager();

                // Batch-preload SummitSelectedPresentation rows for all presentations
                // in the given set. getSelectionStatus() on each Presentation then uses the
                // preloaded data instead of firing its own DQL per presentation.
                // Filters match getSelectionStatus()'s constants exactly.
                try {
                    $selections = $em->createQuery(
                        'SELECT sp, p FROM ' . SummitSelectedPresentation::class . ' sp ' .
                        'JOIN sp.presentation p ' .
                        'JOIN sp.list l ' .
                        'WHERE p.id IN (:ids) ' .
                        'AND sp.collection = :collection ' .
                        'AND l.list_type = :list_type ' .
                        'AND l.list_class = :list_class'
                    )
                    ->setParameter('ids', $presentationIds)
                    ->setParameter('collection', SummitSelectedPresentation::CollectionSelected)
                    ->setParameter('list_type', SummitSelectedPresentationList::Group)
                    ->setParameter('list_class', SummitSelectedPresentationList::Session)
                    ->getResult();

                    // Group by presentation id and feed each Presentation entity.
                    $byPresentation = [];
                    foreach ($selections as $sp) {
                        $pid = $sp->getPresentation()->getId();
                        $byPresentation[$pid][] = $sp;
                    }
                    foreach ($events as $event) {
                        if ($event instanceof Presentation && method_exists($event, 'setPreloadedSessionSelections')) {
                            $event->setPreloadedSessionSelections($byPresentation[$event->getId()] ?? []);
                        }
                    }
                } catch (\Exception $ex) {
                    Log::warning('DoctrineSummitEventRepository::preloadEventRelations selection-status preload failed', [
                        'error' => $ex->getMessage(),
                    ]);
                }

                $assignments = $em->createQuery(
                    'SELECT a, s, m FROM ' . \App\Models\Foundation\Summit\Speakers\PresentationSpeakerAssignment::class . ' a ' .
                    'JOIN a.speaker s ' .
                    'LEFT JOIN s.member m ' .
                    'WHERE a.presentation IN (:ids)'
                )->setParameter('ids', $presentationIds)->getResult();

                // Stuff each speaker's preloaded assignment-order cache so that
                // PresentationSpeaker::getPresentationAssignmentOrder() does not
                // fall back to an EXTRA_LAZY matching() query per (speaker,presentation)
                // pair. The serializer calls this once per speaker per presentation.
                foreach ($assignments as $a) {
                    $speaker = method_exists($a, 'getSpeaker') ? $a->getSpeaker() : null;
                    $presentation = method_exists($a, 'getPresentation') ? $a->getPresentation() : null;
                    if ($speaker && $presentation && method_exists($speaker, 'setPreloadedAssignmentOrder')) {
                        $speaker->setPreloadedAssignmentOrder($presentation->getId(), $a->getOrder());
                    }
                }

                // Batch-preload PresentationMaterial rows so the serializer's
                // getMediaUploads/getSlides/getLinks/etc. iterates from memory instead
                // of firing one query per presentation. Selecting both p and m makes
                // this a fetch-join that populates p.materials with the rows.
                try {
                    $em->createQuery(
                        'SELECT p, m FROM ' . Presentation::class . ' p ' .
                        'LEFT JOIN p.materials m ' .
                        'WHERE p.id IN (:ids)'
                    )->setParameter('ids', $presentationIds)->getResult();
                } catch (\Exception $ex) {
                    Log::warning('DoctrineSummitEventRepository::preloadEventRelations materials preload failed', [
                        'error' => $ex->getMessage(),
                    ]);
                }

            } catch (\Exception $ex) {
                Log::warning('DoctrineSummitEventRepository::preloadEventRelations speaker+member preload failed', [
                    'error' => $ex->getMessage(),
                ]);
            }
        }
    }

    /**
     * @param QueryBuilder $query
     * @param Filter|null $filter
     * @param Order|null $order
     * @return QueryBuilder
     */
    protected function applyExtraSelects(QueryBuilder $query, ?Filter $filter = null, ?Order $order = null):QueryBuilder
    {
        if(!is_null($order) && $order->hasOrder('actions')) {
            //Weighted sub-query using the following distribution:
            // - Action is completed     => weight = 2
            // - Action is not completed => weight = 1
            // - No associated actions   => weight = 0
            $query = $query->addSelect(
                "SUM(CASE WHEN (a.is_completed = 1) THEN 2 WHEN (a.is_completed = 0) THEN 1 ELSE 0 END) AS HIDDEN HIDDEN_COMPLETED_ACTIONS_COUNT");
            $query->groupBy("e");
        }
        return $query;
    }


    /**
     * @param int $event_id
     */
    public function cleanupScheduleAndFavoritesForEvent(int $event_id): void
    {

        $query = "DELETE Member_Schedule FROM Member_Schedule WHERE SummitEventID = {$event_id};";
        $this->getEntityManager()->getConnection()->executeStatement($query);

        $query = "DELETE `Member_FavoriteSummitEvents` FROM `Member_FavoriteSummitEvents` WHERE SummitEventID = {$event_id};";
        $this->getEntityManager()->getConnection()->executeStatement($query);
    }

    /**
     * @param PagingInfo $paging_info
     * @param Filter|null $filter
     * @param Order|null $order
     * @return PagingResponse
     */
    public function getAllByPageLocationTBD(PagingInfo $paging_info, Filter $filter = null, Order $order = null)
    {

        $query = $this->getEntityManager()->createQueryBuilder()
            ->select("e")
            ->from($this->getBaseEntity(), "e")
            ->innerJoin("e.type", "et", Join::ON)
            ->leftJoin(Presentation::class, 'p', 'WITH', 'e.id = p.id')
            ->leftJoin(PresentationType::class, 'et2', 'WITH', 'et.id = et2.id')
            ->leftJoin("e.location", 'l', Join::LEFT_JOIN)
            ->where("l.id is null or l.id = 0");

        $query = $this->applyExtraJoins($query, $filter, $order);

        if (!is_null($filter)) {
            $filter->apply2Query($query, $this->getFilterMappings($filter));
        }

        if (!is_null($order)) {
            $order->apply2Query($query, $this->getOrderMappings());
        } else {
            //default order
            $query = $query->addOrderBy("e.start_date", 'ASC');
            $query = $query->addOrderBy("e.end_date", 'ASC');
        }

        $can_view_private_events = self::isCurrentMemberOnGroup(IGroup::SummitAdministrators);

        if (!$can_view_private_events) {
            $idx = 1;
            foreach (self::$forbidden_classes as $forbidden_class) {
                $query = $query
                    ->andWhere("not e INSTANCE OF :forbidden_class" . $idx);
                $query->setParameter("forbidden_class" . $idx, $forbidden_class);
                $idx++;
            }
        }

        $query = $query
            ->setFirstResult($paging_info->getOffset())
            ->setMaxResults($paging_info->getPerPage());

        $paginator = new Paginator($query, $fetchJoinCollection = true);
        $total = $paginator->count();
        $data = [];

        foreach ($paginator as $entity)
            $data[] = $entity;

        return new PagingResponse
        (
            $total,
            $paging_info->getPerPage(),
            $paging_info->getCurrentPage(),
            $paging_info->getLastPage($total),
            $data
        );
    }

    /**
     * @param Summit $summit ,
     * @param array $external_ids
     * @return mixed
     */
    public function getPublishedEventsBySummitNotInExternalIds(Summit $summit, array $external_ids)
    {
        $query = $this->getEntityManager()->createQueryBuilder()
            ->select("e")
            ->from($this->getBaseEntity(), "e")
            ->join('e.summit', 's', Join::WITH, " s.id = :summit_id")
            ->where('e.published = 1')
            ->andWhere('e.external_id not in (:external_ids)')
            ->setParameter('summit_id', $summit->getId())
            ->setParameter('external_ids', $external_ids);

        return $query->getQuery()->getResult();
    }

    /**
     * @param int $summit_id ,
     * @return array
     */
    public function getPublishedEventsIdsBySummit(int $summit_id): array
    {
        $query = $this->getEntityManager()
            ->createQueryBuilder()
            ->select("e.id")
            ->from($this->getBaseEntity(), "e")
            ->join('e.summit', 's', Join::WITH, " s.id = :summit_id")
            ->where('e.published = 1')
            ->setParameter('summit_id', $summit_id);

        $res = $query->getQuery()->getArrayResult();
        return array_column($res, 'id');
    }

    /**
     * @param PagingInfo $paging_info
     * @param Filter|null $filter
     * @param Order|null $order
     * @return PagingResponse
     */
    public function getAllPublishedTagsByPage(PagingInfo $paging_info, Filter $filter = null, Order $order = null): PagingResponse
    {

        $query = $this->getEntityManager()->createQueryBuilder()
            ->select("distinct t")
            ->from(Tag::class, "t")
            ->join("t.events", 'e')
            ->leftJoin(Presentation::class, 'p', 'WITH', 'e.id = p.id');

        if (!is_null($filter)) {
            $filter->apply2Query($query, [
                'tag' => 't.tag:json_string',
                'summit_id' => new DoctrineJoinFilterMapping
                (
                    'e.summit',
                    's',
                    "s.id  :operator :value"
                ),
            ]);
        }

        if (!is_null($order)) {
            $order->apply2Query($query, [
                'tag' => 't.tag',
            ]);
        } else {
            $query = $query->addOrderBy("t.tag", 'ASC');
        }

        $query = $query
            ->setFirstResult($paging_info->getOffset())
            ->setMaxResults($paging_info->getPerPage());

        $paginator = new Paginator($query, $fetchJoinCollection = true);
        $total = $paginator->count();
        $data = [];

        foreach ($paginator as $entity)
            $data[] = $entity;

        return new PagingResponse
        (
            $total,
            $paging_info->getPerPage(),
            $paging_info->getCurrentPage(),
            $paging_info->getLastPage($total),
            $data
        );
    }

    /**
     * @param int $summit_id ,
     * @return int
     */
    public function getLastPresentationOrderBySummit(int $summit_id): int
    {
        try {
            $query = $this->getEntityManager()
                ->createQueryBuilder()
                ->select("MAX(p.custom_order)")
                ->from(Presentation::class, "p")
                ->join("p.summit", "s", Join::WITH, "s.id = :summit_id")
                ->setParameter("summit_id", $summit_id);

            return intval($query->getQuery()->getSingleScalarResult());
        } catch (\Exception $ex) {
            Log::warning($ex);
            return 0;
        }
    }


    /**
     * @param Summit $summit
     * @param string $overflow_key
     * @return SummitEvent|null
     */
    public function getBySummitAndOverflowStreamKey(Summit $summit, string $overflow_key): ?SummitEvent
    {
            return $this->getEntityManager()->createQueryBuilder()
                ->select("e")
                ->from($this->getBaseEntity(), "e")
                ->where('e.overflow_stream_key = :overflow_stream_key')
                ->andWhere("e.published = 1 and e.overflow_streaming_url is not null and e.occupancy = :occupancy")
                ->andWhere('e.summit = :summit')
                ->setParameter('summit', $summit)
                ->setParameter('overflow_stream_key', trim($overflow_key))
                ->setParameter('occupancy', SummitEvent::OccupancyOverflow)
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
    }

    /**
     * @param int $summit_id
     * @return bool
     * @throws \Doctrine\DBAL\Driver\Exception
     */
    public function deleteAllBySummit(int $summit_id):bool{
        try {
            $sql = <<<SQL
DELETE E FROM SummitEvent E WHERE E.SummitID = :summit_id;
SQL;

            $stmt = $this->getEntityManager()->getConnection()->prepare($sql);
            return $stmt->executeStatement([
                'summit_id' => $summit_id,
            ]) > 0;

        }
        catch (\Exception $ex)
        {
            Log::error($ex);
        }
    }
}
