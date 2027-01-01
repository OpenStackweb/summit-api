<?php namespace App\Services\Model;
/**
 * Copyright 2018 OpenStack Foundation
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

use App\Jobs\Emails\ProcessAttendeesEmailRequestJob;
use App\Jobs\Emails\Registration\Attendees\SummitAttendeeExcerptEmail;
use App\Jobs\Utils\JobDispatcher;
use App\Models\Foundation\Summit\Repositories\ISummitAttendeeBadgeRepository;
use App\Services\Apis\ExternalRegistrationFeeds\IExternalRegistrationFeedFactory;
use App\Services\Model\Imp\Traits\ParametrizedSendEmails;
use App\Services\Model\Strategies\EmailActions\EmailActionsStrategyFactory;
use App\Utils\AES;
use Doctrine\DBAL\TransactionIsolationLevel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use libs\utils\ITransactionService;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use models\main\ICompanyRepository;
use models\main\IMemberRepository;
use models\main\ITagRepository;
use models\main\Member;
use models\main\Tag;
use models\summit\factories\SummitAttendeeFactory;
use models\summit\factories\SummitAttendeeNoteFactory;
use models\summit\ISummitAttendeeRepository;
use models\summit\ISummitAttendeeTicketRepository;
use models\summit\ISummitRegistrationPromoCodeRepository;
use models\summit\ISummitRepository;
use models\summit\ISummitTicketTypeRepository;
use models\summit\Summit;
use models\summit\SummitAttendee;
use models\summit\SummitAttendeeBadge;
use models\summit\SummitAttendeeCheckInLog;
use models\summit\SummitAttendeeNote;
use models\summit\SummitAttendeeTicket;
use services\apis\IEventbriteAPI;
use services\model\IAttendeeEmailFilterFields;
use services\model\ISummitAttendeeCheckInLogService;
use utils\Filter;
use utils\FilterElement;
use utils\FilterParser;
use utils\PagingInfo;

/**
 * Class AttendeeService
 * @package App\Services\Model
 */
final class AttendeeService extends AbstractService implements IAttendeeService
{
    /**
     * @var ISummitAttendeeRepository
     */
    private $attendee_repository;

    /**
     * @var IMemberRepository
     */
    private $member_repository;

    /**
     * @var ISummitTicketTypeRepository
     */
    private $ticket_type_repository;

    /**
     * @var ISummitAttendeeTicketRepository
     */
    private $ticket_repository;

    /**
     * @var IEventbriteAPI
     */
    private $eventbrite_api;

    /**
     * @var ISummitRegistrationPromoCodeRepository
     */
    private $promo_code_repository;

    /**
     * @var ISummitRepository
     */
    private $summit_repository;

    /**
     * @var ISummitAttendeeBadgeRepository
     */
    private $badge_repository;

    /**
     * @var ICompanyRepository
     */
    private $company_repository;

    /**
     * @var ITagRepository
     */
    private $tag_repository;

    /**
     * @var IExternalRegistrationFeedFactory
     */
    private $registration_feed_factory;

    /**
     * @var ISummitAttendeeCheckInLogService
     */
    private $check_in_log_service;

    /**
     * @param IExternalRegistrationFeedFactory $registration_feed_factory
     * @param ISummitAttendeeRepository $attendee_repository
     * @param IMemberRepository $member_repository
     * @param ISummitAttendeeTicketRepository $ticket_repository
     * @param ISummitTicketTypeRepository $ticket_type_repository
     * @param ISummitRegistrationPromoCodeRepository $promo_code_repository
     * @param ISummitRepository $summit_repository
     * @param ISummitAttendeeBadgeRepository $badge_repository
     * @param IEventbriteAPI $eventbrite_api
     * @param ICompanyRepository $company_repository
     * @param ITagRepository $tag_repository
     * @param ITransactionService $tx_service
     */
    public function __construct
    (
        IExternalRegistrationFeedFactory       $registration_feed_factory,
        ISummitAttendeeRepository              $attendee_repository,
        IMemberRepository                      $member_repository,
        ISummitAttendeeTicketRepository        $ticket_repository,
        ISummitTicketTypeRepository            $ticket_type_repository,
        ISummitRegistrationPromoCodeRepository $promo_code_repository,
        ISummitRepository                      $summit_repository,
        ISummitAttendeeBadgeRepository         $badge_repository,
        IEventbriteAPI                         $eventbrite_api,
        ICompanyRepository                     $company_repository,
        ITagRepository                         $tag_repository,
        ITransactionService                    $tx_service,
        ISummitAttendeeCheckInLogService       $check_in_log_service
    )
    {
        parent::__construct($tx_service);
        $this->check_in_log_service = $check_in_log_service;
        $this->attendee_repository = $attendee_repository;
        $this->ticket_repository = $ticket_repository;
        $this->member_repository = $member_repository;
        $this->ticket_type_repository = $ticket_type_repository;
        $this->promo_code_repository = $promo_code_repository;
        $this->eventbrite_api = $eventbrite_api;
        $this->summit_repository = $summit_repository;
        $this->badge_repository = $badge_repository;
        $this->company_repository = $company_repository;
        $this->tag_repository = $tag_repository;
        $this->registration_feed_factory = $registration_feed_factory;
    }

    /**
     * @param SummitAttendee $attendee
     * @param array $payload
     * @return mixed|SummitAttendee
     */
    private function populateTags(SummitAttendee $attendee, array $payload): SummitAttendee {
        $attendee->clearTags();
        foreach ($payload['tags'] as $val) {
            $tag = $this->tag_repository->getByTag($val);
            if ($tag == null) {
                Log::debug(sprintf("AttendeeService::populateTags creating tag %s", $val));
                $tag = new Tag($val);
            }
            $attendee->addTag($tag);
        }
        return $attendee;
    }

    /**
     * @param Summit $summit
     * @param array $data
     * @return mixed|SummitAttendee
     * @throws \Exception
     */
    public function addAttendee(Summit $summit, array $data)
    {
        return $this->tx_service->transaction(function () use ($summit, $data) {

            $member = null;
            $member_id = $data['member_id'] ?? 0;
            $member_id = intval($member_id);
            $email = $data['email'] ?? null;
            $manager_id = $data['manager_id'] ?? 0;

            if($manager_id == 0 && empty($email) && $member_id == 0){
                throw new ValidationException("You should define a member_id, an email or a manager_id.");
            }

            if ($member_id > 0 && !empty($email)) {
                // both are defined
                throw new ValidationException("You should define a member_id or an email, not both.");
            }

            if ($member_id > 0) {

                $member = $this->member_repository->getById($member_id);
                if (!$member instanceof Member)
                    throw new EntityNotFoundException("member not found");

                $old_attendee = $this->attendee_repository->getBySummitAndMember($summit, $member);

                if (!is_null($old_attendee))
                    throw new ValidationException
                    (
                        sprintf
                        (
                            "attendee already exist for summit id %s and member id %s",
                            $summit->getId(),
                            $member->getIdentifier()
                        )
                    );

            } else if (!empty($email)) {
                // no member_id was given, but the email happens to belong to a known member account ...
                // resolve it so the new attendee is linked to it
                $member = $this->member_repository->getByEmail(trim($email));

                if (!is_null($member)) {
                    $old_attendee = $this->attendee_repository->getBySummitAndMember($summit, $member);

                    if (!is_null($old_attendee))
                        throw new ValidationException
                        (
                            sprintf
                            (
                                "attendee already exist for summit id %s and member id %s",
                                $summit->getId(),
                                $member->getIdentifier()
                            )
                        );
                }
            }

            if (!empty($email)) {
                $old_attendee = $this->attendee_repository->getBySummitAndEmail($summit, trim($email));
                if (!is_null($old_attendee))
                    throw new ValidationException
                    (
                        sprintf
                        (
                            "Attendee already exist for summit id %s and email %s.",
                            $summit->getId(),
                            trim($data['email'])
                        )
                    );
            }
            $manager = null;
            if($manager_id > 0){
                $manager = $this->attendee_repository->getById($manager_id);
                if(!$manager instanceof SummitAttendee)
                    throw new EntityNotFoundException("Manager not found.");
            }

            $attendee = SummitAttendeeFactory::build($summit, $data, $member, $manager);

            // tags
            if (isset($data['tags'])) {
                $attendee = $this->populateTags($attendee, $data);
            }

            $this->attendee_repository->add($attendee);

            if ($attendee->hasCheckedIn()) {
                // created already checked in (previous state was not checked in)
                $this->check_in_log_service->log
                (
                    $attendee,
                    SummitAttendeeCheckInLog::ActionCheckedIn,
                    SummitAttendeeCheckInLog::SourceAdminUI
                );
            }

            $attendee->updateStatus();

            return $attendee;
        });
    }

    /**
     * @param Summit $summit
     * @param int $attendee_id
     * @return void
     * @throws ValidationException
     * @throws EntityNotFoundException
     */
    public function deleteAttendee(Summit $summit, $attendee_id)
    {
        return $this->tx_service->transaction(function () use ($summit, $attendee_id) {

            $attendee = $summit->getAttendeeById($attendee_id);
            if (is_null($attendee))
                throw new EntityNotFoundException();

            $this->attendee_repository->delete($attendee);
        });
    }

    /**
     * @param Summit $summit
     * @param int $attendee_id
     * @param array $payload
     * @return SummitAttendee
     * @throws ValidationException
     * @throws EntityNotFoundException
     */
    public function updateAttendee(Summit $summit, $attendee_id, array $payload)
    {
        return $this->tx_service->transaction(function () use ($summit, $attendee_id, $payload) {

            Log::debug(sprintf("SummitAttendeeService::updateAttendee summit %s attendee %s payload %s", $summit->getId(), $attendee_id, json_encode($payload)));
            $manager_id = $payload['manager_id'] ?? 0;
            $member_id = $payload['member_id'] ?? 0;
            $member_id = intval($member_id);
            $email = $payload['email'] ?? null;

            $attendee = $summit->getAttendeeById($attendee_id);
            if (is_null($attendee))
                throw new EntityNotFoundException(sprintf("Attendee does not belongs to summit id %s.", $summit->getId()));

            $member = null;
            if ($member_id > 0) {
                $member = $this->member_repository->getById($member_id);

                if (!$member instanceof Member)
                    throw new EntityNotFoundException("Member not found.");

                $old_attendee = $this->attendee_repository->getBySummitAndMember($summit, $member);
                if (!is_null($old_attendee) && $old_attendee->getId() != $attendee->getId())
                    throw new ValidationException(sprintf("Another attendee (%s) already exist for summit id %s and member id %s.", $old_attendee->getId(), $summit->getId(), $member->getIdentifier()));
            } else if (!empty($email)) {
                // no member_id was given, but the email happens to belong to a known member account ...
                // resolve it so we don't clear a link that is actually still valid, or so an explicit
                // email reassignment picks up the member it now belongs to
                $member = $this->member_repository->getByEmail(trim($email));

                if (!is_null($member)) {
                    $old_attendee = $this->attendee_repository->getBySummitAndMember($summit, $member);
                    if (!is_null($old_attendee) && $old_attendee->getId() != $attendee->getId())
                        throw new ValidationException(sprintf("Another attendee (%s) already exist for summit id %s and member id %s.", $old_attendee->getId(), $summit->getId(), $member->getIdentifier()));
                }
            }

            if (!empty($email)) {
                $old_attendee = $this->attendee_repository->getBySummitAndEmail($summit, trim($email));
                if (!is_null($old_attendee) && $old_attendee->getId() != $attendee->getId())
                    throw new ValidationException(sprintf("Attendee already exist for summit id %s and email %s.", $summit->getId(), trim($email)));
            }

            // check if attendee already exist for this summit
            if (isset($payload['extra_questions']) && !$attendee->hasAllowedExtraQuestions()) {
                Log::debug(sprintf("SummitAttendeeService::updateAttendee attendee %s does not have allowed extra questions.", $attendee->getId()));
                // dont not overwrite extra questions
                unset($payload['extra_questions']);
            }

            // tags
            if (isset($payload['tags'])) {
                $attendee = $this->populateTags($attendee, $payload);
            }

            $manager = null;
            if($manager_id > 0){
                $manager = $this->attendee_repository->getById($manager_id);
                if(!$manager instanceof SummitAttendee)
                    throw new EntityNotFoundException("Manager not found.");
            }

            $was_checked_in = $attendee->hasCheckedIn();
            $reason = trim(strval($payload['reason'] ?? ''));

            SummitAttendeeFactory::populate($summit, $attendee, $payload, $member, false, $manager);

            if ($was_checked_in && !$attendee->hasCheckedIn() && $reason === '') {
                // check out from admin UI requires a reason; decided on the resulting state (same one
                // that drives the log) and the transaction rolls the change back
                throw new ValidationException("A reason is required to check out an attendee.");
            }

            if ($was_checked_in !== $attendee->hasCheckedIn()) {
                $this->check_in_log_service->log
                (
                    $attendee,
                    $attendee->hasCheckedIn()
                        ? SummitAttendeeCheckInLog::ActionCheckedIn
                        : SummitAttendeeCheckInLog::ActionCheckedOut,
                    SummitAttendeeCheckInLog::SourceAdminUI,
                    $attendee->hasCheckedIn() ? null : $reason
                );
            }

            $attendee->updateStatus();
            return $attendee;
        });
    }

    /**
     * @param SummitAttendee $attendee
     * @param int $ticket_id
     * @return SummitAttendeeTicket
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function deleteAttendeeTicket(SummitAttendee $attendee, $ticket_id)
    {
        return $this->tx_service->transaction(function () use ($attendee, $ticket_id) {
            $ticket = $attendee->getTicketById($ticket_id);
            if (is_null($ticket)) {
                throw new EntityNotFoundException(sprintf("ticket id %s does not belongs to attendee id %s", $ticket_id, $attendee->getId()));
            }
            $attendee->removeTicket($ticket);
        });
    }

    /**
     * @param Summit $summit
     * @param int $page_nbr
     * @return mixed
     */
    public function updateRedeemedPromoCodes(Summit $summit, $page_nbr = 1)
    {
        return $this->tx_service->transaction(function () use ($summit, $page_nbr) {
            $response = $this->eventbrite_api->getAttendees($summit, $page_nbr);

            if (!isset($response['pagination'])) return false;
            if (!isset($response['attendees'])) return false;
            $pagination = $response['pagination'];
            $attendees = $response['attendees'];
            $has_more_items = boolval($pagination['has_more_items']);

            foreach ($attendees as $attendee) {
                if (!isset($attendee['promotional_code'])) continue;
                $promotional_code = $attendee['promotional_code'];
                if (!isset($promotional_code['code'])) continue;
                $code = $promotional_code['code'];

                $promo_code = $this->promo_code_repository->getBySummitAndCode($summit, $code);
                if (is_null($promo_code)) continue;
                $promo_code->setRedeemed(true);
            }

            return $has_more_items;
        });
    }

    /**
     * @param Summit $summit
     * @param SummitAttendee $attendee
     * @param Member $other_member
     * @param int $ticket_id
     * @return SummitAttendeeTicket
     * @throws \Exception
     */
    public function reassignAttendeeTicketByMember(Summit $summit, SummitAttendee $attendee, Member $other_member, int $ticket_id): SummitAttendeeTicket
    {
        return $this->tx_service->transaction(function () use ($summit, $attendee, $other_member, $ticket_id) {
            $ticket = $this->ticket_repository->getByIdExclusiveLock($ticket_id);

            if (is_null($ticket) || !$ticket instanceof SummitAttendeeTicket) {
                throw new EntityNotFoundException("ticket not found");
            }

            $new_owner = $this->attendee_repository->getBySummitAndMember($summit, $other_member);
            if (is_null($new_owner)) {
                $new_owner = SummitAttendeeFactory::build($summit, [
                    'first_name' => $other_member->getFirstName(),
                    'last_name' => $other_member->getLastName(),
                    'email' => $other_member->getEmail(),
                ], $other_member);
                $this->attendee_repository->add($new_owner);
            }

            $attendee->sendRevocationTicketEmail($ticket);

            $attendee->removeTicket($ticket);

            $new_owner->addTicket($ticket);

            $ticket->generateQRCode();
            $ticket->generateHash();

            if ($ticket->hasBadge()) {
                try {
                    $ticket->getBadge()->generateQRCode();
                } catch (\Exception $ex) {
                    Log::error($ex);
                }
            }

            if ($summit->isRegistrationSendTicketEmailAutomatically())
                $new_owner->sendInvitationEmail($ticket);

            return $ticket;
        });
    }


    /**
     * @param Summit $summit
     * @param SummitAttendee $attendee
     * @param int $ticket_id
     * @param array $payload
     * @return SummitAttendeeTicket
     * @throws \Exception
     */
    public function reassignAttendeeTicket(Summit $summit, SummitAttendee $attendee, int $ticket_id, array $payload): SummitAttendeeTicket
    {
        return $this->tx_service->transaction(function () use ($summit, $attendee, $ticket_id, $payload) {

            Log::debug
            (
                sprintf
                (
                    "AttendeeService::reassignAttendeeTicket summit %s attendee %s ticket %s payload %s.",
                    $summit->getId(),
                    $attendee->getId(),
                    $ticket_id,
                    json_encode($payload)
                )
            );

            $ticket = $this->ticket_repository->getByIdExclusiveLock($ticket_id);

            if (is_null($ticket) || !$ticket instanceof SummitAttendeeTicket) {
                throw new EntityNotFoundException("ticket not found.");
            }

            $attendee_email = $payload['attendee_email'] ?? null;

            Log::debug
            (
                sprintf
                (
                    "AttendeeService::reassignAttendeeTicket trying to get attendee %s for summit %s.",
                    $attendee_email,
                    $summit->getId()
                )
            );

            $new_owner = $this->attendee_repository->getBySummitAndEmail($summit, $attendee_email);

            if (is_null($new_owner)) {
                Log::debug(sprintf("AttendeeService::reassignAttendeeTicket attendee %s does no exists .. creating it.", $attendee_email));
                $attendee_payload = [
                    'email' => $attendee_email
                ];

                $new_owner = SummitAttendeeFactory::build
                (
                    $summit,
                    $attendee_payload,
                    $this->member_repository->getByEmail($attendee_email)
                );

                $this->attendee_repository->add($new_owner, true);
            }

            $attendee_payload = [];

            if (isset($payload['attendee_first_name']))
                $attendee_payload['first_name'] = $payload['attendee_first_name'];

            if (isset($payload['attendee_last_name']))
                $attendee_payload['last_name'] = $payload['attendee_last_name'];

            if (isset($payload['attendee_company']))
                $attendee_payload['company'] = $payload['attendee_company'];

            if (isset($payload['extra_questions']))
                $attendee_payload['extra_questions'] = $payload['extra_questions'];

            SummitAttendeeFactory::populate($summit, $new_owner, $attendee_payload, $new_owner->getMember());

            Log::debug
            (
                sprintf
                (
                    "AttendeeService::reassignAttendeeTicket revoking ticket %s from attendee %s (%s).",
                    $ticket_id,
                    $attendee->getId(),
                    $attendee->getEmail()
                )
            );

            $attendee->sendRevocationTicketEmail($ticket);
            $attendee->removeTicket($ticket);
            $attendee->updateStatus();

            Log::debug
            (
                sprintf
                (
                    "AttendeeService::reassignAttendeeTicket adding ticket %s to attendee %s (%s).",
                    $ticket_id,
                    $new_owner->getId(),
                    $new_owner->getEmail()
                )
            );

            $new_owner->addTicket($ticket);

            $ticket->generateQRCode();
            $ticket->generateHash();
            $new_owner->updateStatus();

            if ($ticket->hasBadge()) {
                try {
                    $ticket->getBadge()->generateQRCode();
                } catch (\Exception $ex) {
                    Log::error($ex);
                }
            }

            if ($summit->isRegistrationSendTicketEmailAutomatically()) {
                Log::debug
                (
                    sprintf
                    (
                        "AttendeeService::reassignAttendeeTicket sending invitation email to new owner %s (%s).",
                        $new_owner->getId(),
                        $new_owner->getEmail()
                    )
                );
                $new_owner->sendInvitationEmail($ticket);
            }

            return $ticket;
        });

    }

    /**
     * @inheritDoc
     */
    public function regenerateAttendeeBadgesQRCodes(SummitAttendee $attendee): void
    {
        Log::debug(sprintf("AttendeeService::regenerateAttendeeBadgesQRCodes attendee %s", $attendee->getId()));
        $badge_ids_to_generate = [];
        foreach ($attendee->getTickets() as $ticket) {
            if (!$ticket->isActive()) continue;
            if (!$ticket->hasBadge()) continue;
            $badge = $ticket->getBadge();
            $badge_ids_to_generate[] = $badge->getId();
        }

        if (empty($badge_ids_to_generate)) return;

        foreach ($badge_ids_to_generate as $badge_id) {
            $this->tx_service->transaction(function () use ($attendee, $badge_id) {
                $badge = $this->badge_repository->getByIdExclusiveLock($badge_id);
                if (!$badge instanceof SummitAttendeeBadge) return;
                Log::debug(sprintf("AttendeeService::regenerateAttendeeBadgesQRCodes attendee %s badge %s", $attendee->getId(), $badge_id));
                try {
                    $badge->generateQRCode();
                } catch (\Exception $ex) {
                    Log::error($ex);
                }
            });
        }
    }

    /**
     * @inheritDoc
     */
    public function triggerSend(Summit $summit, array $payload, $filter = null): void
    {
        $process_db_chunk_size = intval(Config::get('emails.attendees_process_db_chunk_size', 2000));
        $process_job_chunk_size = intval(Config::get('emails.attendees_process_job_chunk_size', 200));

        Log::debug
        (
            sprintf
            (
                "AttendeeService::triggerSend summit %s email_flow_event %s attendees_ids_count %s has_filter %s process_db_chunk_size %s process_job_chunk_size %s",
                $summit->getId(),
                $payload['email_flow_event'] ?? '',
                isset($payload['attendees_ids']) ? count($payload['attendees_ids']) : 0,
                !is_null($filter) ? 'yes' : 'no',
                $process_db_chunk_size,
                $process_job_chunk_size
            )
        );

        if (isset($payload['attendees_ids'])) {
            $ids = $payload['attendees_ids'];
        } else {
            $parsedFilter = !is_null($filter) ? FilterParser::parse($filter, IAttendeeEmailFilterFields::OPERATORS) : new Filter();
            if (!$parsedFilter->hasFilter("summit_id"))
                $parsedFilter->addFilterCondition(FilterElement::makeEqual('summit_id', $summit->getId()));
            // One root transaction at REPEATABLE READ around the whole scan, not one per page: every
            // LIMIT/OFFSET page then reads the same InnoDB snapshot, so an attendee that is deleted or
            // stops matching the filter while the loop runs cannot shift later rows and silently drop
            // one id. READ COMMITTED (the transaction service default) takes a fresh snapshot per
            // statement and would leave that cross-page drift in place. Reads only - no locks held.
            $ids = $this->tx_service->transaction(function () use ($parsedFilter, $process_db_chunk_size) {
                $ids = [];
                $page = 1;
                do {
                    $currentPage = $this->attendee_repository->getAllIdsByPage(new PagingInfo($page, $process_db_chunk_size), $parsedFilter);
                    $ids = array_merge($ids, $currentPage);
                    $page++;
                } while (count($currentPage) > 0);
                return $ids;
            }, TransactionIsolationLevel::REPEATABLE_READ);
        }

        if (isset($payload['excluded_attendees_ids'])) {
            $ids = array_diff($ids, $payload['excluded_attendees_ids']);
        }

        $ids = array_values(array_unique($ids));

        if (empty($ids)) {
            Log::debug(sprintf("AttendeeService::triggerSend summit %s no attendees matched, nothing dispatched", $summit->getId()));
            return;
        }

        Log::debug(sprintf("AttendeeService::triggerSend got %s attendees to process", count($ids)));

        // JobDispatcher, not ::dispatch(): a queue-backend failure part-way through this loop
        // would otherwise abort the request with some chunks already queued and the rest lost,
        // and an operator retry would re-email the chunks that already went out. withDbFallback()
        // fails over to the database queue (and runs sync on a double failure) so the loop
        // completes. Same pattern as SpeakerService::triggerSendEmails.
        // Stamped once per run (not per chunk) so every chunk's resume check, if the chunk is
        // ever retried, compares against the same instant this run started.
        $dispatched_at = time();
        $chunk_nbr = 1;
        foreach (array_chunk($ids, $process_job_chunk_size) as $chunk) {
            $chunkPayload = $payload;
            $chunkPayload['attendees_ids'] = $chunk;
            $chunkPayload['dispatched_at'] = $dispatched_at;
            unset($chunkPayload['excluded_attendees_ids']);
            // resume_since is set only by ProcessAttendeesEmailRequestJob::handle() on a retry -
            // a caller-supplied value must never reach a first-attempt chunk.
            unset($chunkPayload['resume_since']);

            Log::debug
            (
                sprintf
                (
                    "AttendeeService::triggerSend sending summit id %s chunk %s attendees count %s",
                    $summit->getId(),
                    $chunk_nbr,
                    count($chunk)
                )
            );

            try {
                JobDispatcher::withDbFallback(
                    job: new ProcessAttendeesEmailRequestJob($summit, $chunkPayload, $filter),
                    logContext: ['summit_id' => $summit->getId(), 'attendee_count' => count($chunk)],
                    primaryConnection: Config::get('queue.default')
                );
                $chunk_nbr++;
            }
            catch (\Throwable $ex){
                // withDbFallback already exhausted the primary connection, the database
                // fallback, and a synchronous run - reaching here means all three failed for
                // this chunk. Log at error (not warning) so it surfaces to alerting; keep the
                // loop going so a bad chunk doesn't also block every sibling chunk that would
                // otherwise succeed.
                Log::error
                (
                    sprintf
                    (
                        "AttendeeService::triggerSend summit %s: chunk of %s attendee(s) failed every dispatch tier (%s: %s). Unprocessed attendee ids: [%s]",
                        $summit->getId(),
                        count($chunk),
                        get_class($ex),
                        $ex->getMessage(),
                        implode(', ', $chunk)
                    ),
                    ['summit_id' => $summit->getId(), 'attendee_ids' => $chunk, 'exception' => $ex]
                );
            }
        }
    }

    use ParametrizedSendEmails;

    /**
     * @param int $summit_id
     * @param array $payload
     * @param Filter|null $filter
     * @return void
     * @throws ValidationException
     */
    public function send(int $summit_id, array $payload, Filter $filter = null): void
    {
        $this->_sendEmails(
            $summit_id,
            $payload,
            "attendees",
            function ($summit, $paging_info, $filter) {

                if (!$filter->hasFilter("summit_id"))
                    $filter->addFilterCondition(FilterElement::makeEqual('summit_id', $summit->getId()));

                return $this->attendee_repository->getAllIdsByPage($paging_info, $filter);
            },
            function
            (
                $summit,
                $flow_event,
                $attendee_id,
                $test_email_recipient,
                $announcement_email_config,
                $filter,
                // Positional contract with ParametrizedSendEmails::_sendEmails: it invokes
                // processCurrentId with (success, error, info) - same order SpeakerService
                // declares. Swapping the last two routes every resume-skip notice into the
                // excerpt as an ERROR line and every strategy error as an INFO line.
                $onDispatchSuccess,
                $onDispatchError,
                $onDispatchInfo) use ($payload) {
                try {
                    $resume_since = $payload['resume_since'] ?? null;
                    $this->tx_service->transaction(function () use (
                        $summit,
                        $flow_event,
                        $attendee_id,
                        $test_email_recipient,
                        $filter,
                        $onDispatchSuccess,
                        $onDispatchError,
                        $onDispatchInfo,
                        $resume_since,
                        $payload
                    ) {
                        Log::debug(sprintf("AttendeeService::send processing attendee id  %s", $attendee_id));

                        $attendee = $this->attendee_repository->getByIdExclusiveLock(intval($attendee_id));
                        if (!$attendee instanceof SummitAttendee)
                            return;

                        // getByIdExclusiveLock is a bare find() by primary key, and nothing upstream
                        // (route middleware, CurrentSummitFinderStrategy) checks that an explicit
                        // attendees_ids entry belongs to the summit this send was requested for.
                        // Skip before any side effect: the email would go out under the wrong
                        // summit's context and the sent-proof would be stamped with its id.
                        if ($attendee->getSummitId() !== $summit->getId()) {
                            Log::warning
                            (
                                sprintf
                                (
                                    "AttendeeService::send attendee %s belongs to summit %s, not to requested summit %s, skipped",
                                    $attendee_id,
                                    $attendee->getSummitId(),
                                    $summit->getId()
                                )
                            );
                            if (!is_null($onDispatchError)) {
                                $onDispatchError
                                (
                                    sprintf
                                    (
                                        "Attendee %s (%s) does not belong to summit %s, skipped.",
                                        $attendee->getEmail(),
                                        $attendee_id,
                                        $summit->getId()
                                    )
                                );
                            }
                            return;
                        }

                        // The strategy records the sent-proof against the Summit it is built with.
                        // $summit is the root entity _sendEmails fetched once, outside this
                        // transaction: after any earlier attendee's transaction failed,
                        // DoctrineTransactionService cleared (or replaced) the EntityManager and
                        // that instance is detached, so a proof referencing it fails at flush
                        // ("A new entity was found through the relationship ...#summit") AFTER
                        // the email was already dispatched - a retried chunk would then re-email
                        // everyone processed after the failure. $attendee->getSummit() is the
                        // managed association of the attendee this transaction just loaded (same
                        // id, the guard above enforces it), so the proof always references a live
                        // entity of the current EntityManager.
                        $emailActionsStrategyFactory = new EmailActionsStrategyFactory();
                        $strategy = $emailActionsStrategyFactory->build($attendee->getSummit(), $flow_event);
                        if ($strategy != null) {
                            $strategy->process($attendee, $test_email_recipient, $onDispatchSuccess, $onDispatchInfo, $onDispatchError, $resume_since);
                        }
                    });
                } catch (\Exception $ex) {
                    Log::warning($ex);
                    // Same as SpeakerService::send: an attendee this chunk could not process must
                    // show in the operator's outcome excerpt as an ERROR line, not only in the log,
                    // or a run that silently skipped an attendee reads exactly like a clean one.
                    if (!is_null($onDispatchError))
                        $onDispatchError($ex->getMessage());
                }
            },
            function($summit, $outcome_email_recipient, $report){
                SummitAttendeeExcerptEmail::dispatch($summit, $outcome_email_recipient, $report);
            },
            $filter
        );
    }

    public function doVirtualCheckin(Summit $summit, int $attendee_id): ?SummitAttendee
    {
        return $this->tx_service->transaction(function () use ($summit, $attendee_id) {

            Log::debug(sprintf("AttendeeService::doVirtualCheckin summit id %s attendee id %s", $summit->getId(), $attendee_id));

            $attendee = $summit->getAttendeeById($attendee_id);
            if (is_null($attendee))
                throw new EntityNotFoundException(sprintf("Attendee does not belongs to summit id %s.", $summit->getId()));

            $attendee->doVirtualChecking();

            return $attendee;
        });
    }

    /**
     * @param Summit $summit
     * @param String $qr_code
     * @return void
     * @throws \Exception
     */
    public function doCheckIn(Summit $summit, string $qr_code): void
    {
        $this->tx_service->transaction(function () use ($summit, $qr_code) {
            Log::debug(sprintf("AttendeeService::doCheckIn summit id %s qr_code %s", $summit->getId(), $qr_code));

            if (!str_starts_with($qr_code, $summit->getBadgeQRPrefix()) && $summit->hasQRCodesEncKey()) {
                Log::debug(sprintf("AttendeeService::doCheckIn summit id %s qr_code %s decrypting", $summit->getId(), $qr_code));
                $qr_code = AES::decrypt($summit->getQRCodesEncKey(), $qr_code)->getData();
            }

            $fields = SummitAttendeeBadge::parseQRCode($qr_code);
            $ticket_number = $fields['ticket_number'];
            $prefix = $fields['prefix'];

            if ($summit->getBadgeQRPrefix() != $prefix)
                throw new ValidationException
                (
                    sprintf
                    (
                        "%s QR CODE is not valid for summit %s Prefix %s.",
                        $qr_code,
                        $summit->getId(),
                        $summit->getBadgeQRPrefix()
                    )
                );

            $badge = $this->badge_repository->getBadgeByTicketNumber($ticket_number);

            if (is_null($badge))
                throw new EntityNotFoundException("Badge not found.");

            $ticket = $badge->getTicket();

            if (is_null($ticket))
                throw new EntityNotFoundException("Badge ticket not found.");

            if (!$ticket->hasOwner())
                throw new EntityNotFoundException("Badge ticket hasn't an owner.");

            $owner = $ticket->getOwner();

            if ($owner->hasCheckedIn())
                throw new ValidationException
                (
                    sprintf
                    (
                        "Attendee %s is already checked in for summit %s.",
                        $owner->getFullName(),
                        $summit->getId()
                    )
                );

            $owner->setSummitHallCheckedIn(true);

            $this->check_in_log_service->log
            (
                $owner,
                SummitAttendeeCheckInLog::ActionCheckedIn,
                SummitAttendeeCheckInLog::SourceBadgeScan
            );
        });
    }

    /**
     * @param int $member_id
     */
    public function updateAttendeesByMemberId(int $member_id): void
    {
        Log::debug(sprintf("AttendeeService::updateAttendeesByMemberId member id %s", $member_id));

        // process attendees with members ...
        $attendees_2_delete = $this->tx_service->transaction(function () use ($member_id) {

            // collection of possible attendees to delete ( dupes )
            $attendees_2_delete = [];
            // try to get the member ...
            $member = $this->member_repository->getByIdRefreshed($member_id);

            if (!$member instanceof Member) {
                Log::debug(sprintf("AttendeeService::updateAttendeesByMemberId member %s not found.", $member_id));
                return $attendees_2_delete;
            }

            // get member data
            $fname = $member->getFirstName();
            $lname = $member->getLastName();
            $email = $member->getEmail();
            $company_name = $member->getCompany();

            Log::debug
            (
                sprintf
                (
                    "AttendeeService::updateAttendeesByMemberId got member %s fname %s lname %s email %s company name %s",
                    $member_id,
                    $fname,
                    $lname,
                    $email,
                    $company_name
                )
            );

            // get all attendees associated to this member ...
            $attendees = $this->attendee_repository->getByMember($member);

            if (!is_null($attendees)) {
                foreach ($attendees as $attendee) {
                    if (!$attendee instanceof SummitAttendee) continue;

                    Log::debug
                    (
                        sprintf
                        (
                            "AttendeeService::updateAttendeesByMemberId updating attendee %s with member %s",
                            $attendee->getId(),
                            $member_id
                        )
                    );

                    // get the summit and to check for dupe attendees
                    $summit = $attendee->getSummit();
                    if (!$summit instanceof Summit) continue;

                    // check if the email is already taken by another attendee of the summit
                    $attendee_with_email = $summit->getAttendeeByEmail($email);
                    $update_email = true;

                    if (!is_null($attendee_with_email) && $attendee_with_email->getId() != $attendee->getId()) {

                        $attendee_without_member = $summit->getAttendeeByEmailAndMemberNotSet($email);

                        if (!is_null($attendee_without_member) && $member->isEmailVerified()) {

                            Log::debug
                            (
                                sprintf
                                (
                                    "AttendeeService::updateAttendeesByMemberId found attendee %s with email %s and member not set ( marking it for deletion ).",
                                    $attendee_without_member->getId(),
                                    $attendee_without_member->getEmail()
                                )
                            );

                            // mark the attendee to be deleted bc its dupe

                            $attendees_2_delete[] = $attendee_without_member->getId();

                            // overwrite email to avoid unique key exception: unique per attendee and
                            // always fits SummitAttendee.Email (varchar 100), unlike email + suffix
                            $attendee_without_member->setEmail(sprintf("%s-deleted", $attendee_without_member->getId()));
                            // flush now: Doctrine runs the UPDATEs in the order the entities were loaded,
                            // and the member's attendee was loaded first, so it would take the email
                            // while this row still has it.
                            $this->attendee_repository->add($attendee_without_member, true);

                            // check if we have ticket and re-assign them
                            if ($attendee_without_member->hasTickets()) {
                                foreach ($attendee_without_member->getTickets() as $ticket) {
                                    Log::debug
                                    (
                                        sprintf
                                        (
                                            "AttendeeService::updateAttendeesByMemberId re-assigning ticket %s from attendee %s to attendee %s",
                                            $ticket->getId(),
                                            $attendee_without_member->getId(),
                                            $attendee->getId()
                                        )
                                    );
                                    $attendee->addTicket($ticket);
                                }
                            }
                        } else {
                            $update_email = false;
                            Log::warning
                            (
                                sprintf
                                (
                                    "AttendeeService::updateAttendeesByMemberId can not update the email of attendee %s of member %s in summit %s: the new email belongs to attendee %s (member %s, email verified %s), keeping attendee email.",
                                    $attendee->getId(),
                                    $member_id,
                                    $summit->getId(),
                                    $attendee_with_email->getId(),
                                    $attendee_with_email->hasMember() ? $attendee_with_email->getMemberId() : 'none',
                                    $member->isEmailVerified() ? 'yes' : 'no'
                                )
                            );
                        }
                    }

                    $attendee->setFirstName($fname);
                    $attendee->setSurname($lname);

                    if ($update_email)
                        $attendee->setEmail($email);

                    // company logic

                    if (!empty($company_name)) {
                        $company = $this->company_repository->getByName($company_name);
                        if (!is_null($company)) {
                            $attendee->setCompany($company);
                            $company_name = $company->getName();
                        } else {
                            $attendee->clearCompany();
                        }
                        $attendee->setCompanyName($company_name);
                    } else {
                        $attendee->clearCompany();
                    }
                }
            }

            return $attendees_2_delete;
        });

        // delete dupe attendees

        if(count($attendees_2_delete)){
            Log::debug(sprintf("AttendeeService::updateAttendeesByMemberId deleting %s attendees", count($attendees_2_delete)));
            $this->tx_service->transaction(function() use($attendees_2_delete){
                foreach ($attendees_2_delete as $attendee_id){
                    $attendee = $this->attendee_repository->getByIdExclusiveLock($attendee_id);
                    Log::debug(sprintf("AttendeeService::updateAttendeesByMemberId deleting attendee %s", $attendee->getId()));
                    $this->attendee_repository->delete($attendee);
                }
            });
        }

        // process attendees without members ...
        $this->tx_service->transaction(function () use ($member_id) {

            // try to get member ...
            $member = $this->member_repository->getByIdRefreshed($member_id);

            if (!$member instanceof Member) {
                Log::debug(sprintf("AttendeeService::updateAttendeesByMemberId member %s not found.", $member_id));
                return;
            }

            // get member data
            $fname = $member->getFirstName();
            $lname = $member->getLastName();
            $email = $member->getEmail();
            $company_name = $member->getCompany();

            $attendees = $this->attendee_repository->getLinkableByMember($member);
            if (!is_null($attendees)) {

                    foreach ($attendees as $attendee) {

                        Log::debug
                        (
                            sprintf
                            (
                                "AttendeeService::updateAttendeesByMemberId updating attendee %s with member %s ( member null )",
                                $attendee->getId(),
                                $member_id
                            )
                        );


                        // set the member
                        $attendee->setMember($member);
                        $attendee->setFirstName($fname);
                        $attendee->setSurname($lname);
                        $attendee->setEmail($email);

                        // company logic
                        if (!empty($company_name)) {
                            $company = $this->company_repository->getByName($company_name);
                            if (!is_null($company)) {
                                $attendee->setCompany($company);
                                $company_name = $company->getName();
                            } else {
                                $attendee->clearCompany();
                            }

                            if (!empty($company_name))
                                $attendee->setCompanyName($company_name);
                        } else {
                            $attendee->clearCompany();
                        }
                    }
                }
            });
    }

    /**
     * @param int $summit_id
     * @return void
     * @throws EntityNotFoundException
     */
    public function resynchAttendeesStatusBySummit(int $summit_id): void
    {
        Log::debug(sprintf("AttendeeService::resynchAttendeesStatusBySummit summit id %s", $summit_id));
        $key = sprintf("AttendeeService::resynchAttendeesStatusBySummit::%s", $summit_id);

        if (Cache::has($key)) {
            Log::debug(sprintf("AttendeeService::resynchAttendeesStatusBySummit summit id %s already running", $summit_id));
            return;
        }

        try {
            Cache::add($key, $key);
            $summit = $this->summit_repository->getById($summit_id);
            if (!$summit instanceof Summit)
                throw new EntityNotFoundException(sprintf("Summit %s not found", $summit_id));

            $count = 0;
            $maxPageSize = 100;
            $current_page = 1;
            $filter = new Filter();
            $filter->addFilterCondition(FilterElement::makeEqual('summit_id', $summit_id));

            do {
                $attendees_ids =
                    $this->tx_service->transaction(function () use ($summit, $current_page, $filter, $maxPageSize) {
                        Log::debug(sprintf("AttendeeService::resynchAttendeesStatusBySummit page %s", $current_page));
                        return $this->attendee_repository->getAllIdsByPage(new PagingInfo($current_page, $maxPageSize), $filter);
                    });

                if (!count($attendees_ids)) {
                    // if we are processing a page, then break it
                    Log::debug
                    (
                        sprintf
                        (
                            "AttendeeService::resynchAttendeesStatusBySummit summit id %s page is empty, ending processing.",
                            $summit_id
                        )
                    );
                    break;
                }

                foreach ($attendees_ids as $attendee_id) {
                    try {
                        $this->tx_service->transaction(function () use ($attendee_id) {
                            $attendee = $this->attendee_repository->getById($attendee_id);
                            if (!$attendee instanceof SummitAttendee) return;
                            $attendee->updateStatus();
                        });
                        $count++;
                    } catch (\Exception $ex) {
                        Log::warning($ex);
                    }
                }
                ++$current_page;
            } while (true);
        } finally {
            Cache::forget($key);
        }

        Log::debug(sprintf("AttendeeService::resynchAttendeesStatusBySummit summit id %s processed %s attendees", $summit_id, $count));
    }

    /**
     * @inheritDoc
     */
    public function upsertAttendeeNote(
        Summit $summit, Member $author, int $attendee_id, ?int $note_id, array $payload): SummitAttendeeNote {

        return $this->tx_service->transaction(function () use ($summit, $author, $attendee_id, $note_id, $payload) {
            Log::debug(sprintf("AttendeeService::upsertAttendeeNote summit id %s, attendee id %s, payload: %s",
                $summit->getId(), $attendee_id, json_encode($payload)));

            $attendee = $summit->getAttendeeById($attendee_id);
            $note = null;

            if (is_null($attendee))
                throw new EntityNotFoundException(sprintf("Attendee does not belong to summit id %s.", $summit->getId()));

            if (!is_null($note_id)) {
                $note = $attendee->getNoteById($note_id);
                if (is_null($note))
                    throw new EntityNotFoundException(sprintf("Attendee note id %s does not belong to attendee id %s.", $note_id, $attendee_id));
            }

            if (is_null($note)) {
                Log::debug(sprintf("AttendeeService::upsertAttendeeNote adding new note. Summit id %s, attendee id %s.",
                    $summit->getId(), $attendee_id));
                $note = SummitAttendeeNoteFactory::build($attendee, $author, $payload);
                $attendee->addNote($note);
            } else {    //update
                Log::debug(sprintf("AttendeeService::upsertAttendeeNote updating note with id %s. Summit id %s, attendee id %s.",
                    $note_id, $summit->getId(), $attendee_id));
                $note = SummitAttendeeNoteFactory::populate($attendee, $author, $note, $payload);
                $note->setContent($payload['content']);
            }

            return $note;
        });
    }

    /**
     * @inheritDoc
     */
    public function deleteAttendeeNote(Summit $summit, int $attendee_id, int $note_id): void {
        $this->tx_service->transaction(function () use ($summit, $attendee_id, $note_id) {
            Log::debug(sprintf("AttendeeService::deleteAttendeeNote summit id %s, attendee id %s, note id %s",
                $summit->getId(), $attendee_id, $note_id));

            $attendee = $summit->getAttendeeById($attendee_id);
            if (is_null($attendee))
                throw new EntityNotFoundException(sprintf("Attendee does not belong to summit id %s.", $summit->getId()));

            $note = $attendee->getNoteById($note_id);
            if (is_null($note))
                throw new EntityNotFoundException(sprintf("Attendee note id %s does not belong to attendee id %s.", $note_id, $attendee_id));

            $attendee->removeNote($note);
        });
    }

    /**
     * @param int $attendee_id
     * @return void
     * @throws \Exception
     */
    public function processAttendeeCheckStatusUpdate(int $attendee_id):void{
        $this->tx_service->transaction(function () use ($attendee_id) {
            Log::debug(sprintf("AttendeeService::processAttendeeCheckStatusUpdate attendee id %s", $attendee_id));
            $attendee = $this->attendee_repository->getByIdRefreshed($attendee_id);
            if (!$attendee instanceof SummitAttendee)
                throw new EntityNotFoundException(sprintf("Attendee %s not found.", $attendee_id));

            $summit = $attendee->getSummit();

            $feed = $this->registration_feed_factory->build($summit);
            if(is_null($feed)){
                Log::warning
                (
                    sprintf
                    (
                        "AttendeeService::processAttendeeCheckStatusUpdate summit %s does not have a external registration feed.",
                        $summit->getId()
                    )
                );
                return;
            }

            $external_id = $attendee->getExternalId();
            if(empty($external_id)){
                Log::warning
                (
                    sprintf
                    (
                        "AttendeeService::processAttendeeCheckStatusUpdate attendee %s does not have an external id.",
                        $attendee_id
                    )
                );
                return;
            }

            Log::debug
            (
                sprintf
                (
                    "AttendeeService::processAttendeeCheckStatusUpdate attendee %s external id %s checked in %b",
                    $attendee_id,
                    $external_id,
                    $attendee->hasCheckedIn()
                )
            );

            if($attendee->hasCheckedIn())
                $feed->checkAttendee($external_id);
            else
                $feed->unCheckAttendee($external_id);
        });
    }
}
