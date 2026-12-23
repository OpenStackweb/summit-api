<?php namespace App\Services;
/**
 * Copyright 2019 OpenStack Foundation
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

use App\Audit\SponsorExtraQuestionDeleteAuditLog;
use App\Events\SponsorServices\SponsorDomainEvents;
use App\Events\SponsorServices\SummitSponsorCreatedEventDTO;
use App\Events\SponsorServices\SummitSponsorshipCreatedEventDTO;
use App\Events\SponsorServices\DeletedEventDTO;
use App\Http\Utils\IFileUploader;
use App\Jobs\SponsorServices\PublishSponsorServiceDomainEventsJob;
use App\Models\Foundation\ExtraQuestions\ExtraQuestionType;
use App\Models\Foundation\ExtraQuestions\ExtraQuestionTypeConstants;
use App\Models\Foundation\ExtraQuestions\ExtraQuestionTypeValue;
use App\Models\Foundation\Main\IFileConstants;
use App\Models\Foundation\Main\Repositories\IAuditLogRepository;
use App\Models\Foundation\Summit\ExtraQuestions\SummitSponsorExtraQuestionType;
use App\Models\Foundation\Summit\Factories\LeadReportSettingsFactory;
use App\Models\Foundation\Summit\Factories\SponsorAdFactory;
use App\Models\Foundation\Summit\Factories\SponsorExtraQuestionFactory;
use App\Models\Foundation\Summit\Factories\SponsorFactory;
use App\Models\Foundation\Summit\Factories\SponsorMaterialFactory;
use App\Models\Foundation\Summit\Factories\SponsorServicesStatisticsFactory;
use App\Models\Foundation\Summit\Factories\SponsorSocialNetworkFactory;
use App\Models\Foundation\Summit\Repositories\ISponsorExtraQuestionTypeRepository;
use App\Models\Foundation\Summit\Repositories\ISummitSponsorshipRepository;
use App\Models\Foundation\Summit\SponsorStatistics;
use App\Models\Foundation\Main\Factories\CompanyFactory;
use App\Services\Model\Imp\ExtraQuestionTypeService;
use App\Services\Model\Imp\SponsorImport\CompanyNameMatcher;
use App\Services\Model\Imp\SponsorImport\SponsorImportPlanner;
use App\Services\Utils\Exceptions\UnacquiredLockException;
use App\Services\Utils\ILockManagerService;
use League\Csv\Reader;
use League\Csv\UnableToProcessCsv;
use models\summit\ISummitRepository;
use services\utils\AmbiguousCommitException;
use Doctrine\Common\Collections\ArrayCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use libs\utils\ITransactionService;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use models\main\Company;
use models\main\File;
use models\main\ICompanyRepository;
use models\main\IMemberRepository;
use models\main\Member;
use models\summit\ISponsorUserInfoGrantRepository;
use models\summit\Sponsor;
use models\summit\SponsorAd;
use models\summit\SponsorBadgeScanExtraQuestionAnswer;
use models\summit\SponsorMaterial;
use models\summit\SponsorSocialNetwork;
use models\summit\Summit;
use models\summit\SummitLeadReportSetting;
use models\summit\SummitSponsorship;
use models\summit\SummitSponsorshipType;
use services\model\ISummitSponsorService;

/**
 * Class SummitSponsorService
 * @package App\Services\Model
 */
final class SummitSponsorService
    extends ExtraQuestionTypeService
    implements ISummitSponsorService
{
    /**
     * @var IMemberRepository
     */
    private $member_repository;

    /**
     * @var ICompanyRepository
     */
    private $company_repository;

     /**
     * @var ISummitSponsorshipRepository
     */
    private $sponsorship_repository;

    /**
     * @var IFileUploader
     */
    private $file_uploader;

    /**
     * @var ISponsorUserInfoGrantRepository
     */
    private $user_info_grant_repository;

    /**
     * @var IAuditLogRepository
     */
    private $audit_log_repository;

    /**
     * @var ISummitRepository
     */
    private $summit_repository;

    /**
     * @var ILockManagerService
     */
    private $lock_service;

    /**
     * @param IMemberRepository $member_repository
     * @param ICompanyRepository $company_repository
     * @param ISponsorExtraQuestionTypeRepository $repository
     * @param ISummitSponsorshipRepository $sponsorship_repository
     * @param ISponsorUserInfoGrantRepository $user_info_grant_repository
     * @param IFileUploader $file_uploader
     * @param IAuditLogRepository $audit_log_repository
     * @param ISummitRepository $summit_repository
     * @param ILockManagerService $lock_service
     * @param ITransactionService $tx_service
     */
    public function __construct
    (
        IMemberRepository          $member_repository,
        ICompanyRepository         $company_repository,
        ISponsorExtraQuestionTypeRepository $repository,
        ISummitSponsorshipRepository $sponsorship_repository,
        ISponsorUserInfoGrantRepository $user_info_grant_repository,
        IFileUploader              $file_uploader,
        IAuditLogRepository        $audit_log_repository,
        ISummitRepository          $summit_repository,
        ILockManagerService        $lock_service,
        ITransactionService        $tx_service
    )
    {
        parent::__construct($tx_service);
        $this->summit_repository = $summit_repository;
        $this->lock_service = $lock_service;
        $this->audit_log_repository = $audit_log_repository;
        $this->user_info_grant_repository = $user_info_grant_repository;
        $this->member_repository = $member_repository;
        $this->company_repository = $company_repository;
        $this->sponsorship_repository = $sponsorship_repository;
        $this->file_uploader = $file_uploader;
        $this->repository = $repository;
    }

    /**
     * @param Summit $summit
     * @param array $payload
     * @return Sponsor
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function addSponsor(Summit $summit, array $payload): Sponsor
    {
        $summit_id = $summit->getId();
        [$sponsor, $new_sponsorships] = $this->tx_service->transaction(function () use ($summit_id, $payload) {
            // resolved per attempt: a retried transaction runs on a fresh EntityManager, where a captured summit is detached
            $summit = $this->summit_repository->getById($summit_id);
            if (!$summit instanceof Summit)
                throw new EntityNotFoundException("Summit not found.");

            $company_id = intval($payload['company_id']);
            $featured_event_id = isset($payload['featured_event_id']) ? intval($payload['featured_event_id']) : 0;

            $company = $this->company_repository->getById($company_id);

            if (!$company instanceof Company)
                throw new EntityNotFoundException("Company not found.");

            $former_sponsor = $summit->getSummitSponsorByCompany($company);
            if (!is_null($former_sponsor)) {
                throw new ValidationException("Company already is sponsor on summit.");
            }

            $payload['company'] = $company;

            if($featured_event_id && $featured_event_id > 0){

                $featured_event = $summit->getEvent($featured_event_id);
                if(is_null($featured_event))
                    throw new EntityNotFoundException("Featured Event not found.");

                $payload['featured_event'] = $featured_event;
            }

            $sponsor = SponsorFactory::build($payload);
            $new_sponsorships = [];

            if(isset($payload['sponsorship_id'])) {
                $type_id = intval($payload['sponsorship_id']);
                $summit_sponsorship_type = $summit->getSummitSponsorshipTypeById($type_id);
                if(is_null($summit_sponsorship_type))
                    throw new EntityNotFoundException("Sponsorship Type $type_id not found.");

                $sponsorship = new SummitSponsorship();
                $sponsorship->setType($summit_sponsorship_type);
                $sponsor->addSponsorship($sponsorship);
                $new_sponsorships[] = $sponsorship;
            } else if(isset($payload['sponsorships'])) {
                foreach ($payload['sponsorships'] as $sponsorship_payload) {
                    $type_id = isset($sponsorship_payload['type_id']) ?
                        intval($sponsorship_payload['type_id']) :
                        intval($sponsorship_payload);
                    $summit_sponsorship_type = $summit->getSummitSponsorshipTypeById($type_id);
                    if(is_null($summit_sponsorship_type))
                        throw new EntityNotFoundException("Sponsorship Type $type_id not found.");

                    $sponsorship = new SummitSponsorship();
                    $sponsorship->setType($summit_sponsorship_type);
                    $sponsor->addSponsorship($sponsorship);
                    $new_sponsorships[] = $sponsorship;
                }
            }

            $summit->addSummitSponsor($sponsor);

            return [$sponsor, $new_sponsorships];
        });

        // never publish an id of 0 to sponsor services
        if ($sponsor->getId() <= 0)
            throw new \RuntimeException("SummitSponsorService::addSponsor sponsor was not persisted; domain events not published.");

        try {
            PublishSponsorServiceDomainEventsJob::dispatch(
                SummitSponsorCreatedEventDTO::fromSummitSponsor($sponsor)->serialize(),
                SponsorDomainEvents::SponsorCreated);
        } catch (\Exception $e) {
            Log::error(sprintf("SummitSponsorService::addSponsor failed to dispatch SponsorCreated for sponsor %s: %s", $sponsor->getId(), $e->getMessage()));
        }

        foreach ($new_sponsorships as $sponsorship) {
            Log::debug(sprintf(
                "SummitSponsorService::addSponsor dispatching SponsorshipCreated for sponsorship %s type %s sponsor %s",
                $sponsorship->getId(),
                $sponsorship->getType()->getId(),
                $sponsor->getId()
            ));
            try {
                PublishSponsorServiceDomainEventsJob::dispatch(
                    SummitSponsorshipCreatedEventDTO::fromSponsorship($sponsorship)->serialize(),
                    SponsorDomainEvents::SponsorshipCreated);
            } catch (\Exception $e) {
                Log::error(sprintf("SummitSponsorService::addSponsor failed to dispatch SponsorshipCreated for sponsorship %s: %s", $sponsorship->getId(), $e->getMessage()));
            }
        }

        return $sponsor;
    }

    /**
     * @param Summit $summit
     * @param UploadedFile $file
     * @param bool $dry_run
     * @return array
     * @throws ValidationException
     */
    public function importSponsors(Summit $summit, UploadedFile $file, bool $dry_run): array
    {
        Log::debug(sprintf("SummitSponsorService::importSponsors summit %s dry_run %s", $summit->getId(), $dry_run ? "true" : "false"));

        $rows = $this->parseSponsorsCsv($file);

        if ($dry_run) {
            return $this->planAndRunSponsorsImport($summit, $rows, true);
        }

        // planning reads the show's sponsors once, so two real runs at the same time would both plan the same creates
        try {
            return $this->lock_service->lock(
                sprintf('summit.%s.sponsors.import.lock', $summit->getId()),
                fn() => $this->planAndRunSponsorsImport($summit, $rows, false),
                ISummitSponsorService::ImportLockLifetime
            );
        } catch (UnacquiredLockException $ex) {
            throw new ValidationException("An import is already running for this show. Try again when it finishes.");
        }
    }

    /**
     * @param Summit $summit
     * @param list<array{row:int,company:string,tier:string}> $rows
     * @param bool $dry_run
     * @return array
     */
    private function planAndRunSponsorsImport(Summit $summit, array $rows, bool $dry_run): array
    {
        $tiers = [];
        foreach ($summit->getSummitSponsorshipTypes() as $summit_sponsorship_type) {
            // the type FK is SET NULL on delete, and getType() is not nullable
            if (!$summit_sponsorship_type instanceof SummitSponsorshipType || !$summit_sponsorship_type->hasType()) continue;
            $type = $summit_sponsorship_type->getType();
            // same trim as CSV cells, so NBSP padding on a stored name can't defeat the match
            $tier_key = mb_strtolower(preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $type->getName()));
            $tiers[$tier_key] = ['id' => $summit_sponsorship_type->getId(), 'name' => $type->getName()];
        }

        $sponsor_company_ids = [];
        foreach ($summit->getSummitSponsors() as $sponsor) {
            if ($sponsor instanceof Sponsor && $sponsor->hasCompany())
                $sponsor_company_ids[] = $sponsor->getCompanyId();
        }

        $planner = new SponsorImportPlanner(
            new CompanyNameMatcher($this->company_repository->getAllIdAndName()),
            $tiers,
            $sponsor_company_ids
        );
        $rows = $planner->plan($rows);

        if (!$dry_run) {
            $rows = $this->executeSponsorsImport($summit, $rows);
        }

        $report = SponsorImportPlanner::summarize($rows, $dry_run);
        $report['rows'] = array_map(static function (array $row): array {
            unset($row['tier_ids']);
            return $row;
        }, $rows);
        return $report;
    }

    /**
     * @param UploadedFile $file
     * @return list<array{row:int,company:string,tier:string}>
     * @throws ValidationException
     */
    private function parseSponsorsCsv(UploadedFile $file): array
    {
        if (!in_array($file->extension(), ['csv', 'txt'])) {
            throw new ValidationException("File does not has a valid extension ('csv').");
        }

        $content = file_get_contents($file->getRealPath());
        if ($content === false || $content === '')
            throw new ValidationException("File content is empty.");

        // Excel's plain "CSV (comma delimited)" export is cp1252 and would create garbled companies
        if (!mb_check_encoding($content, 'UTF-8'))
            throw new ValidationException("File is not UTF-8 encoded. In Excel, use Save As > CSV UTF-8.");

        try {
            $csv = Reader::createFromString($content);
            $csv->setHeaderOffset(0);

            // messages never echo file content: the admin UI renders them as HTML
            $required_columns = ['company', 'tier'];
            $columns = [];
            foreach ($csv->getHeader() as $header) {
                // Excel can leave a trailing NBSP on a header
                $normalized = mb_strtolower(preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string)$header));
                $required = array_search($normalized, $required_columns, true);
                if ($required === false) continue;
                if (isset($columns[$normalized]))
                    throw new ValidationException(sprintf("File has more than one %s column.", $required_columns[$required]));
                $columns[$normalized] = $header;
            }
            foreach ($required_columns as $required) {
                if (!isset($columns[$required]))
                    throw new ValidationException(sprintf("File is missing the %s column.", $required));
            }

            $rows = [];
            foreach ($csv->getRecords() as $offset => $record) {
                $company = (string)($record[$columns['company']] ?? '');
                $tier = (string)($record[$columns['tier']] ?? '');
                // blank row; cells may hold only NBSP
                if (!preg_match('/[^\s\x{00A0}]/u', $company . $tier)) continue;
                // fail on the first row over the cap instead of building the whole file
                if (count($rows) >= ISummitSponsorService::ImportMaxRows)
                    throw new ValidationException(sprintf("File has more than %d rows.", ISummitSponsorService::ImportMaxRows));
                $rows[] = ['row' => $offset + 1, 'company' => $company, 'tier' => $tier];
            }
        } catch (UnableToProcessCsv $ex) {
            Log::warning(sprintf("SummitSponsorService::importSponsors CSV is not valid: %s", $ex->getMessage()));
            throw new ValidationException("CSV is not valid.");
        }

        return $rows;
    }

    /**
     * Runs the planned creates in order, each through its own transaction(s); never wrapped in an outer one,
     * so addSponsor publishes its domain events after its own commit. A failed row is reported and skipped;
     * only a commit with an unknown outcome stops the run.
     * addSponsor resolves the summit by id inside its transaction, so a failed row (which clears the
     * EntityManager and detaches $summit) does not affect the rows after it.
     * @param Summit $summit
     * @param list<array> $rows
     * @return list<array>
     */
    private function executeSponsorsImport(Summit $summit, array $rows): array
    {
        $could_not_confirm = "Could not confirm whether this sponsor was saved; the import stopped here. Check the sponsor list before importing this file again.";
        $could_not_create = "Could not create this sponsor.";

        foreach ($rows as $index => $row) {
            if ($row['action'] !== 'create') continue;

            $company_created = null;
            try {
                $company_id = $row['company']['id'];
                if ($row['company']['match'] === 'new') {
                    $name = $row['company']['name'];
                    try {
                        $company = $this->tx_service->transaction(function () use ($name) {
                            $company = CompanyFactory::build(['name' => $name]);
                            $this->company_repository->add($company, true);
                            return $company;
                        });
                    } catch (AmbiguousCommitException $ex) {
                        Log::error(sprintf("SummitSponsorService::importSponsors summit %s row %s: %s", $summit->getId(), $row['row'], $ex->getMessage()), ['exception' => $ex]);
                        return SponsorImportPlanner::markStopped($rows, $index, sprintf(
                            'Could not confirm whether company "%s" was saved; the import stopped here. Check the sponsor list before importing this file again.',
                            $name));
                    }
                    $company_id = $company->getId();
                    $rows[$index]['company']['id'] = $company_id;
                    $company_created = sprintf(' Company "%s" was created.', $company->getName());
                }

                $sponsor = $this->addSponsor($summit, [
                    'company_id' => $company_id,
                    'sponsorships' => array_map(static fn(int $type_id): array => ['type_id' => $type_id], $row['tier_ids']),
                ]);
                $rows[$index]['sponsor_id'] = $sponsor->getId();
            } catch (AmbiguousCommitException $ex) {
                // the sponsor may or may not exist; continuing could hide that, so stop and report
                Log::error(sprintf("SummitSponsorService::importSponsors summit %s row %s: %s", $summit->getId(), $row['row'], $ex->getMessage()), ['exception' => $ex]);
                return SponsorImportPlanner::markStopped($rows, $index, $could_not_confirm . ($company_created ?? ''));
            } catch (\Throwable $ex) {
                Log::error(sprintf("SummitSponsorService::importSponsors summit %s row %s: %s", $summit->getId(), $row['row'], $ex->getMessage()), ['exception' => $ex]);
                $rows = SponsorImportPlanner::markFailed($rows, $index, $could_not_create . ($company_created ?? ''));
            }
        }
        return $rows;
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param array $payload
     * @return Sponsor
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function updateSponsor(Summit $summit, int $sponsor_id, array $payload): Sponsor
    {
        [$sponsor, $added_sponsorships, $removed_sponsorship_ids, $updated_sponsorships] = $this->tx_service->transaction(function () use ($summit, $sponsor_id, $payload) {
            Log::debug
            (
                sprintf
                (
                    "SummitSponsorService::updateSponsor summit %s sponsor id %s payload %s",
                    $summit->getId(),
                    $sponsor_id,
                    json_encode($payload)
                )
            );

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $company = null;

            if (isset($payload['company_id'])) {
                $company_id = intval($payload['company_id']);
                $company = $this->company_repository->getById($company_id);
                if (!$company instanceof Company)
                    throw new EntityNotFoundException("Company not found.");
            }

            if (!is_null($company)) {
                $former_sponsor = $summit->getSummitSponsorByCompany($company);
                if (!is_null($former_sponsor) && $former_sponsor->getId() != $sponsor_id) {
                    throw new ValidationException("Company already is sponsor on summit.");
                }
            }

            if(isset($payload['featured_event_id'])){

                $summit_sponsor->clearFeaturedEvent();
                $featured_event_id = intval($payload['featured_event_id']);
                if($featured_event_id > 0 ) {

                    $featured_event = $summit->getEvent($featured_event_id);
                    if (is_null($featured_event))
                        throw new EntityNotFoundException("Featured Event not found.");

                    $payload['featured_event'] = $featured_event;
                }
            }

            $added_sponsorships = [];
            $removed_sponsorship_ids = [];
            $updated_sponsorships = [];

            if(isset($payload['sponsorship_id'])) {
                $type_id = intval($payload['sponsorship_id']);

                $summit_sponsorship_type = $summit->getSummitSponsorshipTypeById($type_id);
                if(is_null($summit_sponsorship_type))
                    throw new EntityNotFoundException("Sponsorship Type $type_id not found.");

                // check if we have that sponsor ship type already
                if($summit_sponsor->hasSponsorships()) {
                    Log::debug
                    (
                        sprintf
                        (
                            "SummitSponsorService::updateSponsor summit %s sponsor id %s sponsorship_id %s has at least one sponsorship, updating it ...",
                            $summit->getId(),
                            $sponsor_id,
                            $type_id
                        )
                    );
                    // update the first
                    $sponsorship = $summit_sponsor->getSponsorships()->first();
                    $sponsorship->setType($summit_sponsorship_type);
                    $updated_sponsorships[] = $sponsorship;
                }
                else {
                    Log::debug
                    (
                        sprintf
                        (
                            "SummitSponsorService::updateSponsor summit %s sponsor id %s sponsorship_id %s creating new sponsorship ...",
                            $summit->getId(),
                            $sponsor_id,
                            $type_id
                        )
                    );
                    // create it
                    $sponsorship = new SummitSponsorship();
                    $sponsorship->setType($summit_sponsorship_type);
                    $summit_sponsor->addSponsorship($sponsorship);
                    $added_sponsorships[] = $sponsorship;
                }

            } else if(isset($payload['sponsorships'])) {
                // do a merge
                // create a dictionary with reduce
                $current_sponsorships = $summit_sponsor->getSponsorships()->reduce(
                    function (array $acc, SummitSponsorship $sp): array {
                        $type = $sp->getType();
                        if ($type) {
                            $acc[$type->getId()] = $sp; // key: type_id => value: sponsorship
                        }
                        return $acc;
                    },
                    []
                );

                $new_sponsorship_types = new ArrayCollection();

                foreach ($payload['sponsorships'] as $sponsorship_payload) {
                    $type_id = isset($sponsorship_payload['type_id']) ?
                        intval($sponsorship_payload['type_id']) :
                        intval($sponsorship_payload);

                    if ($type_id <= 0) {
                        throw new ValidationException("Invalid sponsorship type payload.");
                    }

                    $summit_sponsorship_type = $summit->getSummitSponsorshipTypeById($type_id);
                    if(is_null($summit_sponsorship_type))
                        throw new EntityNotFoundException("Sponsorship Type $type_id not found.");

                    $new_sponsorship_types->add($summit_sponsorship_type);
                }

                // Remove types not in the new list
                foreach ($current_sponsorships as $type_id => $sponsorship) {
                    if (!$new_sponsorship_types->contains($sponsorship->getType())) {
                        $removed_sponsorship_ids[] = $sponsorship->getId(); // capture id before Doctrine clears it on DELETE
                        $summit_sponsor->removeSponsorship($sponsorship);
                    }
                }

                // Add new sponsorship not already in current
                foreach ($new_sponsorship_types as $type) {
                    if (!isset($current_sponsorships[$type->getId()])) {
                        $sponsorship = new SummitSponsorship();
                        $sponsorship->setType($type);
                        $summit_sponsor->addSponsorship($sponsorship);
                        $added_sponsorships[] = $sponsorship;
                    }
                }

            }

            if (!is_null($company))
                $payload['company'] = $company;

            $sponsor = SponsorFactory::populate($summit_sponsor, $payload);

            if (isset($payload['order']) && intval($payload['order']) != $sponsor->getOrder()) {
                // request to update order
                $summit->recalculateSummitSponsorOrder($sponsor, $payload['order']);
            }

            return [$sponsor, $added_sponsorships, $removed_sponsorship_ids, $updated_sponsorships];
        });

        try {
            PublishSponsorServiceDomainEventsJob::dispatch(
                SummitSponsorCreatedEventDTO::fromSummitSponsor($sponsor)->serialize(),
                SponsorDomainEvents::SponsorUpdated);
        } catch (\Exception $e) {
            Log::error(sprintf("SummitSponsorService::updateSponsor failed to dispatch SponsorUpdated for sponsor %s: %s", $sponsor_id, $e->getMessage()));
        }

        foreach ($removed_sponsorship_ids as $sponsorship_id) {
            Log::debug(sprintf(
                "SummitSponsorService::updateSponsor dispatching SponsorshipRemoved for sponsorship %s sponsor %s",
                $sponsorship_id,
                $sponsor_id
            ));
            try {
                PublishSponsorServiceDomainEventsJob::dispatch(
                    ['id' => $sponsorship_id],
                    SponsorDomainEvents::SponsorshipRemoved);
            } catch (\Exception $e) {
                Log::error(sprintf("SummitSponsorService::updateSponsor failed to dispatch SponsorshipRemoved for sponsorship %s: %s", $sponsorship_id, $e->getMessage()));
            }
        }

        foreach ($added_sponsorships as $sponsorship) {
            Log::debug(sprintf(
                "SummitSponsorService::updateSponsor dispatching SponsorshipCreated for sponsorship %s type %s sponsor %s",
                $sponsorship->getId(),
                $sponsorship->getType()->getId(),
                $sponsor_id
            ));
            try {
                PublishSponsorServiceDomainEventsJob::dispatch(
                    SummitSponsorshipCreatedEventDTO::fromSponsorship($sponsorship)->serialize(),
                    SponsorDomainEvents::SponsorshipCreated);
            } catch (\Exception $e) {
                Log::error(sprintf("SummitSponsorService::updateSponsor failed to dispatch SponsorshipCreated for sponsorship %s: %s", $sponsorship->getId(), $e->getMessage()));
            }
        }

        foreach ($updated_sponsorships as $sponsorship) {
            Log::debug(sprintf(
                "SummitSponsorService::updateSponsor dispatching SponsorshipUpdated for sponsorship %s type %s sponsor %s",
                $sponsorship->getId(),
                $sponsorship->getType()->getId(),
                $sponsor_id
            ));
            try {
                PublishSponsorServiceDomainEventsJob::dispatch(
                    SummitSponsorshipCreatedEventDTO::fromSponsorship($sponsorship)->serialize(),
                    SponsorDomainEvents::SponsorshipUpdated);
            } catch (\Exception $e) {
                Log::error(sprintf("SummitSponsorService::updateSponsor failed to dispatch SponsorshipUpdated for sponsorship %s: %s", $sponsorship->getId(), $e->getMessage()));
            }
        }

        return $sponsor;
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function deleteSponsor(Summit $summit, int $sponsor_id): void
    {
        $sponsor = $this->tx_service->transaction(function () use ($summit, $sponsor_id) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $summit->removeSummitSponsor($summit_sponsor);
            return $summit_sponsor;
        });

        PublishSponsorServiceDomainEventsJob::dispatch(
            DeletedEventDTO::fromId($sponsor_id)->serialize(),
            SponsorDomainEvents::SponsorDeleted);
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $member_id
     * @return Sponsor
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function addSponsorUser(Summit $summit, int $sponsor_id, int $member_id): Sponsor
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $member_id) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);

            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $member = $this->member_repository->getById($member_id);

            if (is_null($member) || !$member instanceof Member)
                throw new EntityNotFoundException("Member not found.");

            $summit_sponsor->addUser($member);

            return $summit_sponsor;

        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $member_id
     * @return Sponsor
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function removeSponsorUser(Summit $summit, int $sponsor_id, int $member_id): Sponsor
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $member_id) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $member = $this->member_repository->getById($member_id);

            if (!$member instanceof Member)
                throw new EntityNotFoundException("Member not found.");

            $summit_sponsor->removeUser($member);

            return $summit_sponsor;

        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param UploadedFile $file
     * @param int $max_file_size
     * @return File
     */
    public function addSponsorSideImage(Summit $summit, int $sponsor_id, UploadedFile $file, $max_file_size = IFileConstants::MaxImageSizeInBytes): File
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $file, $max_file_size) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            if (!in_array($file->extension(), IFileConstants::ValidImageExtensions)) {
                throw new ValidationException(sprintf("File does not has a valid extension (%s).", implode(",", IFileConstants::ValidImageExtensions)));
            }

            if ($file->getSize() > $max_file_size) {
                throw new ValidationException(sprintf("File exceeds max_file_size (%s MB).", ($max_file_size / 1024) / 1024));
            }

            $photo = $this->file_uploader->build($file, sprintf('summits/%s/sponsors/%s', $summit->getId(), $summit_sponsor->getId()), true);
            $summit_sponsor->setSideImage($photo);

            return $photo;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     */
    public function deleteSponsorSideImage(Summit $summit, int $sponsor_id): void
    {
        $this->tx_service->transaction(function () use ($summit, $sponsor_id) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $summit_sponsor->clearSideImage();
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param UploadedFile $file
     * @param int $max_file_size
     * @return File
     */
    public function addSponsorHeaderImage(Summit $summit, int $sponsor_id, UploadedFile $file, $max_file_size = IFileConstants::MaxImageSizeInBytes): File
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $file, $max_file_size) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            if (!in_array($file->extension(), IFileConstants::ValidImageExtensions)) {
                throw new ValidationException(sprintf("File does not has a valid extension (%s).", implode(",", IFileConstants::ValidImageExtensions)));
            }

            if ($file->getSize() > $max_file_size) {
                throw new ValidationException(sprintf("File exceeds max_file_size (%s MB).", ($max_file_size / 1024) / 1024));
            }

            $photo = $this->file_uploader->build($file, sprintf('summits/%s/sponsors/%s', $summit->getId(), $summit_sponsor->getId()), true);
            $summit_sponsor->setHeaderImage($photo);

            return $photo;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     */
    public function deleteSponsorHeaderImage(Summit $summit, int $sponsor_id): void
    {
        $this->tx_service->transaction(function () use ($summit, $sponsor_id) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $summit_sponsor->clearHeaderImage();
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param UploadedFile $file
     * @param int $max_file_size
     * @return File
     */
    public function addSponsorHeaderImageMobile(Summit $summit, int $sponsor_id, UploadedFile $file, $max_file_size = IFileConstants::MaxImageSizeInBytes): File
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $file, $max_file_size) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            if (!in_array($file->extension(), IFileConstants::ValidImageExtensions)) {
                throw new ValidationException(sprintf("File does not has a valid extension (%s).", implode(",", IFileConstants::ValidImageExtensions)));
            }

            if ($file->getSize() > $max_file_size) {
                throw new ValidationException(sprintf("File exceeds max_file_size (%s MB).", ($max_file_size / 1024) / 1024));
            }

            $photo = $this->file_uploader->build($file, sprintf('summits/%s/sponsors/%s', $summit->getId(), $summit_sponsor->getId()), true);
            $summit_sponsor->setHeaderImageMobile($photo);

            return $photo;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     */
    public function deleteSponsorHeaderImageMobile(Summit $summit, int $sponsor_id): void
    {
        $this->tx_service->transaction(function () use ($summit, $sponsor_id) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $summit_sponsor->clearHeaderImageMobile();
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param UploadedFile $file
     * @param int $max_file_size
     * @return File
     */
    public function addSponsorCarouselAdvertiseImage(Summit $summit, int $sponsor_id, UploadedFile $file, $max_file_size = IFileConstants::MaxImageSizeInBytes): File
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $file, $max_file_size) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            if (!in_array($file->extension(), IFileConstants::ValidImageExtensions)) {
                throw new ValidationException(sprintf("File does not has a valid extension (%s).", implode(",", IFileConstants::ValidImageExtensions)));
            }

            if ($file->getSize() > $max_file_size) {
                throw new ValidationException(sprintf("File exceeds max_file_size (%s MB).", ($max_file_size / 1024) / 1024));
            }

            $photo = $this->file_uploader->build($file, sprintf('summits/%s/sponsors/%s', $summit->getId(), $summit_sponsor->getId()), true);
            $summit_sponsor->setCarouselAdvertiseImage($photo);

            return $photo;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     */
    public function deleteSponsorCarouselAdvertiseImage(Summit $summit, int $sponsor_id): void
    {
        $this->tx_service->transaction(function () use ($summit, $sponsor_id) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $summit_sponsor->clearCarouselAdvertiseImage();
        });
    }


    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param array $payload
     * @return SponsorAd
     */
    public function addSponsorAd(Summit $summit, int $sponsor_id, array $payload): SponsorAd
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $payload) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $ad = SponsorAdFactory::build($payload);

            $summit_sponsor->addAd($ad);

            return $ad;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $ad_id
     * @param $
     * @param array $payload
     * @return SponsorAd
     */
    public function updateSponsorAd(Summit $summit, int $sponsor_id, int $ad_id, array $payload): SponsorAd
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $ad_id, $payload) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $ad = $summit_sponsor->getAdById($ad_id);
            if (is_null($ad))
                throw new EntityNotFoundException("Sponsor Ad not found.");

            $ad = SponsorAdFactory::populate($ad, $payload);

            if (isset($payload['order']) && intval($payload['order']) != $ad->getOrder()) {
                // request to update order
                $summit_sponsor->recalculateAdOrder($ad, intval($payload['order']));
            }

            return $ad;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $ad_id
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function deleteSponsorAd(Summit $summit, int $sponsor_id, int $ad_id): void
    {
        $this->tx_service->transaction(function () use ($summit, $sponsor_id, $ad_id) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $ad = $summit_sponsor->getAdById($ad_id);
            if (is_null($ad))
                throw new EntityNotFoundException("Sponsor Ad not found.");

            $summit_sponsor->removeAd($ad);
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $ad_id
     * @param UploadedFile $file
     * @param int $max_file_size
     * @return File
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function addSponsorAdImage(Summit $summit, int $sponsor_id, int $ad_id, UploadedFile $file, $max_file_size = IFileConstants::MaxImageSizeInBytes): File
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $ad_id, $file, $max_file_size) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $ad = $summit_sponsor->getAdById($ad_id);
            if (is_null($ad))
                throw new EntityNotFoundException("Sponsor Ad not found.");

            if (!in_array($file->extension(), IFileConstants::ValidImageExtensions)) {
                throw new ValidationException(sprintf("File does not has a valid extension (%s).", implode(",", IFileConstants::ValidImageExtensions)));
            }

            if ($file->getSize() > $max_file_size) {
                throw new ValidationException(sprintf("File exceeds max_file_size (%s MB).", ($max_file_size / 1024) / 1024));
            }

            $photo = $this->file_uploader->build($file, sprintf('summits/%s/sponsors/%s/ads/%s', $summit->getId(), $summit_sponsor->getId(), $ad->getId()), true);
            $ad->setImage($photo);
            return $photo;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $ad_id
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function deleteSponsorAdImage(Summit $summit, int $sponsor_id, int $ad_id): void
    {
        $this->tx_service->transaction(function () use ($summit, $sponsor_id, $ad_id) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $ad = $summit_sponsor->getAdById($ad_id);
            if (is_null($ad))
                throw new EntityNotFoundException("Sponsor Ad not found.");

            $ad->clearImage();
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param array $payload
     * @return SponsorMaterial
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function addSponsorMaterial(Summit $summit, int $sponsor_id, array $payload): SponsorMaterial
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $payload) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $former_material = $summit_sponsor->getMaterialByName(trim($payload['name']));

            if(!is_null($former_material))
                throw new ValidationException(sprintf("Material name %s already exists on sponsor %s.", $former_material->getName(), $summit_sponsor->getId()));

            $material = SponsorMaterialFactory::build($payload);

            $summit_sponsor->addMaterial($material);

            return $material;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $material_id
     * @param array $payload
     * @return SponsorMaterial
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function updateSponsorMaterial(Summit $summit, int $sponsor_id, int $material_id, array $payload): SponsorMaterial
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $material_id, $payload) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $material = $summit_sponsor->getMaterialById($material_id);
            if (is_null($material))
                throw new EntityNotFoundException("Sponsor Material not found.");

            if(isset($payload['name'])) {
                $former_material = $summit_sponsor->getMaterialByName(trim($payload['name']));

                if (!is_null($former_material) && $material->getId() !== $former_material->getId())
                    throw new ValidationException(sprintf("Material name %s already exists on sponsor %s.", $former_material->getName(), $summit_sponsor->getId()));

            }

            $material = SponsorMaterialFactory::populate($material, $payload);

            if (isset($payload['order']) && intval($payload['order']) != $material->getOrder()) {
                // request to update order
                $summit_sponsor->recalculateMaterialOrder($material, intval($payload['order']));
            }

            return $material;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $material_id
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function deleteSponsorMaterial(Summit $summit, int $sponsor_id, int $material_id): void
    {
        $this->tx_service->transaction(function () use ($summit, $sponsor_id, $material_id) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $material = $summit_sponsor->getMaterialById($material_id);
            if (is_null($material))
                throw new EntityNotFoundException("Sponsor Material not found.");

            $summit_sponsor->removeMaterial($material);
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param array $payload
     * @return SponsorSocialNetwork
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function addSponsorSocialNetwork(Summit $summit, int $sponsor_id, array $payload): SponsorSocialNetwork
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $payload) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $social_network = SponsorSocialNetworkFactory::build($payload);

            $summit_sponsor->addSocialNetwork($social_network);

            return $social_network;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $social_network_id
     * @param array $payload
     * @return SponsorSocialNetwork
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function updateSponsorSocialNetwork(Summit $summit, int $sponsor_id, int $social_network_id, array $payload): SponsorSocialNetwork
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $social_network_id, $payload) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $social_network = $summit_sponsor->getSocialNetworkById($social_network_id);

            if(!$social_network instanceof SponsorSocialNetwork)
                throw new EntityNotFoundException("Sponsor Social network not found.");

            $social_network = SponsorSocialNetworkFactory::populate($social_network, $payload);

            return $social_network;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $social_network_id
     * @return SponsorSocialNetwork
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function deleteSponsorSocialNetwork(Summit $summit, int $sponsor_id, int $social_network_id): void
    {
        $this->tx_service->transaction(function () use ($summit, $sponsor_id, $social_network_id) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $social_network = $summit_sponsor->getSocialNetworkById($social_network_id);

            if(!$social_network instanceof SponsorSocialNetwork)
                throw new EntityNotFoundException("Sponsor Social network not found.");

            $summit_sponsor->removeSocialNetwork($social_network);
        });
    }

    /**
     * @inheritDoc
     */
    public function addSponsorExtraQuestion(Summit $summit, int $sponsor_id, array $payload): SummitSponsorExtraQuestionType
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $payload) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $extra_question = SponsorExtraQuestionFactory::build($payload);

            // check that question is not duplicated ( name / label ) on Order Extra Questions

            $formerQuestion = $summit->getOrderExtraQuestionByLabel($extra_question->getLabel());
            if(!is_null($formerQuestion))
                throw new ValidationException
                (
                    sprintf
                    (
                        "Extra Question with label %s already exists for Attendee Extra Questions (%s) on summit.",
                        $extra_question->getLabel(),
                        $formerQuestion->getId()
                    )
                );

            $formerQuestion = $summit->getOrderExtraQuestionByName($extra_question->getName());
            if(!is_null($formerQuestion))
                throw new ValidationException
                (
                    sprintf
                    (
                        "Extra Question with name %s already exists for Attendee Extra Questions (%s) on summit.",
                        $extra_question->getName(),
                        $formerQuestion->getId()
                    )
                );

            $summit_sponsor->addExtraQuestion($extra_question);

            return $extra_question;
        });
    }

    /**
     * @inheritDoc
     */
    public function updateSponsorExtraQuestion(Summit $summit, int $sponsor_id, int $extra_question_id, array $payload): SummitSponsorExtraQuestionType
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $extra_question_id, $payload) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $extra_question = $summit_sponsor->getExtraQuestionById($extra_question_id);

            if(!$extra_question instanceof SummitSponsorExtraQuestionType)
                throw new EntityNotFoundException("Sponsor extra question not found.");

            $extra_question = SponsorExtraQuestionFactory::populate($extra_question, $payload);

            // check that question is not duplicated ( name / label ) on Order Extra Questions

            $formerQuestion = $summit->getOrderExtraQuestionByLabel($extra_question->getLabel());
            if(!is_null($formerQuestion))
                throw new ValidationException
                (
                    sprintf
                    (
                        "Extra Question with label %s already exists for Attendee Extra Questions (%s) on summit.",
                        $extra_question->getLabel(),
                        $formerQuestion->getId()
                    )
                );

            $formerQuestion = $summit->getOrderExtraQuestionByName($extra_question->getName());
            if(!is_null($formerQuestion))
                throw new ValidationException
                (
                    sprintf
                    (
                        "Extra Question with name %s already exists for Attendee Extra Questions (%s) on summit.",
                        $extra_question->getName(),
                        $formerQuestion->getId()
                    )
                );

            if (isset($payload['order']) && intval($payload['order']) != $extra_question->getOrder()) {
                // request to update order
                $summit_sponsor->recalculateQuestionOrder($extra_question, intval($payload['order']));
            }

            return $extra_question;
        });
    }

    /**
     * @inheritDoc
     */
    public function deleteSponsorExtraQuestion
    (
        Summit  $summit,
        int     $sponsor_id,
        int     $extra_question_id,
        Member  $deleted_by,
        ?string $reason,
        ?bool   $delete_answers
    ): void
    {
        $reason = $this->requireDeleteReason($reason);
        $delete_answers = $this->requireDeleteAnswers($delete_answers);

        $audit_data = $this->tx_service->transaction(function () use ($summit, $sponsor_id, $extra_question_id, $deleted_by, $reason, $delete_answers) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $extra_question = $summit_sponsor->getExtraQuestionById($extra_question_id);

            if (!$extra_question instanceof SummitSponsorExtraQuestionType)
                throw new EntityNotFoundException("Sponsor extra question not found.");

            // serialize with badge scan ingestion: an answer committed after the read below would be
            // cascade deleted (ExtraQuestionAnswer.QuestionID is ON DELETE CASCADE) without being counted
            $this->repository->lockQuestion($extra_question);

            // a count is enough to refuse, the answers are only loaded when they are going to be removed
            $answers_count = $this->repository->countBadgeScanAnswersByQuestion($extra_question);

            if ($answers_count > 0 && !$delete_answers) {
                throw new ValidationException(
                    sprintf(
                        "%s collected answers will be permanently deleted. Send delete_answers=true to confirm.",
                        $answers_count
                    )
                );
            }

            // the FK would cascade the delete anyway, the explicit removal goes through the ORM so
            // orphan removal, LastEdited and the onFlush audit run, and the count is exact (see lockQuestion)
            $answers = $answers_count > 0 ? $this->repository->getBadgeScanAnswersByQuestion($extra_question) : [];
            foreach ($answers as $answer) {
                $this->removeBadgeScanAnswer($answer);
            }

            $label = $extra_question->getLabel();
            $summit_sponsor->removeExtraQuestion($extra_question);

            return SponsorExtraQuestionDeleteAuditLog::record(
                $this->audit_log_repository,
                $deleted_by,
                $summit,
                $summit_sponsor,
                SponsorExtraQuestionDeleteAuditLog::TargetQuestion,
                $extra_question_id,
                $label,
                $reason,
                $answers_count
            );
        });

        SponsorExtraQuestionDeleteAuditLog::emit($audit_data);
    }

    /**
     * @inheritDoc
     */
    public function getSponsorExtraQuestionUsage(Summit $summit, int $sponsor_id, int $extra_question_id): array
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $extra_question_id) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $extra_question = $summit_sponsor->getExtraQuestionById($extra_question_id);

            if (!$extra_question instanceof SummitSponsorExtraQuestionType)
                throw new EntityNotFoundException("Sponsor extra question not found.");

            return array_merge(
                [
                    'answers_count' => $this->repository->countBadgeScanAnswersByQuestion($extra_question),
                ],
                $this->getScanActivity($summit_sponsor)
            );
        });
    }

    /**
     * Removes a collected answer from its badge scan (the scan owns it, orphan removal deletes it).
     * @param SponsorBadgeScanExtraQuestionAnswer $answer
     */
    private function removeBadgeScanAnswer(SponsorBadgeScanExtraQuestionAnswer $answer): void
    {
        $scan = $answer->getBadgeScan();
        if (is_null($scan)) {
            $this->repository->delete($answer);
            return;
        }
        $scan->removeExtraQuestionAnswer($answer);
        $scan->updateLastEdited();
    }

    /**
     * @param string|null $reason
     * @return string
     * @throws ValidationException
     */
    private function requireDeleteReason(?string $reason): string
    {
        $reason = trim($reason ?? '');
        if ($reason === '')
            throw new ValidationException("A reason is required to delete.");
        return $reason;
    }

    /**
     * @param bool|null $delete_answers
     * @return bool
     * @throws ValidationException
     */
    private function requireDeleteAnswers(?bool $delete_answers): bool
    {
        if (is_null($delete_answers))
            throw new ValidationException("delete_answers is required (true or false).");
        return $delete_answers;
    }

    /**
     * Badge scan activity of the sponsor, to see what is at stake before deleting.
     * It does not prove devices have nothing pending, only the devices can show that.
     * @param Sponsor $sponsor
     * @return array
     */
    private function getScanActivity(Sponsor $sponsor): array
    {
        $reps = [];
        foreach ($this->user_info_grant_repository->getScanActivityBySponsor($sponsor) as $row) {
            $last_scan_date = $row['last_scan_date'];
            $reps[] = [
                'member_id'      => intval($row['member_id']),
                'first_name'     => $row['first_name'],
                'last_name'      => $row['last_name'],
                'email'          => $row['email'],
                'scans_count'    => intval($row['scans_count']),
                'last_scan_date' => $last_scan_date instanceof \DateTimeInterface
                    ? $last_scan_date->getTimestamp()
                    : (new \DateTime($last_scan_date))->getTimestamp(),
            ];
        }
        return [
            'reps_count' => count($reps),
            'reps'       => $reps,
        ];
    }

    /**
     * Collected answers that use an option. The answer value holds the ids of the
     * selected options separated by commas, so it is matched id by id: a plain
     * substring match would take 15 for 115 and a legacy free text like "15 apples" for 15.
     * Answers whose only selected option is this one are to be deleted, the others
     * only lose the id from their list.
     * @param ExtraQuestionType $question
     * @param int $value_id
     * @return array [SponsorBadgeScanExtraQuestionAnswer[] $to_delete, array<array{0: SponsorBadgeScanExtraQuestionAnswer, 1: string}> $to_modify]
     */
    private function splitAnswersUsingOption(ExtraQuestionType $question, int $value_id): array
    {
        $to_delete = [];
        $to_modify = [];
        foreach ($this->repository->getBadgeScanAnswersByQuestion($question) as $answer) {
            $selected = array_map('trim', explode(ExtraQuestionTypeConstants::AnswerCharDelimiter, $answer->getValue()));
            $remaining = array_values(array_filter(
                $selected,
                fn(string $id) => $id !== '' && !(ctype_digit($id) && intval($id) === $value_id)
            ));
            $uses_option = count($remaining) !== count(array_filter($selected, fn(string $id) => $id !== ''));
            if (!$uses_option) continue;
            if (count($remaining) === 0)
                $to_delete[] = $answer;
            else
                $to_modify[] = [$answer, implode(ExtraQuestionTypeConstants::AnswerCharDelimiter, $remaining)];
        }
        return [$to_delete, $to_modify];
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $question_id
     * @param array $payload
     * @return ExtraQuestionTypeValue
     * @throws \Exception
     */
    public function addExtraQuestionValue(Summit $summit, int $sponsor_id, int $question_id, array $payload): ExtraQuestionTypeValue
    {

        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $question_id, $payload) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $extra_question = $summit_sponsor->getExtraQuestionById($question_id);

            if(!$extra_question instanceof SummitSponsorExtraQuestionType)
                throw new EntityNotFoundException("Sponsor extra question not found.");

            return parent::_addExtraQuestionValue($extra_question, $payload);
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param int $question_id
     * @param int $value_id
     * @param array $payload
     * @return ExtraQuestionTypeValue
     * @throws \Exception
     */
    public function updateExtraQuestionValue(Summit $summit, int $sponsor_id, int $question_id, int $value_id, array $payload): ExtraQuestionTypeValue
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $question_id, $value_id, $payload) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $extra_question = $summit_sponsor->getExtraQuestionById($question_id);

            if(!$extra_question instanceof SummitSponsorExtraQuestionType)
                throw new EntityNotFoundException("Sponsor extra question not found.");

            return parent::_updateExtraQuestionValue($extra_question, $value_id,  $payload);
        });
    }

    /**
     * @inheritDoc
     */
    public function deleteExtraQuestionValue
    (
        Summit  $summit,
        int     $sponsor_id,
        int     $question_id,
        int     $value_id,
        Member  $deleted_by,
        ?string $reason,
        ?bool   $delete_answers
    ): void
    {
        $reason = $this->requireDeleteReason($reason);
        $delete_answers = $this->requireDeleteAnswers($delete_answers);

        $audit_data = $this->tx_service->transaction(function () use ($summit, $sponsor_id, $question_id, $value_id, $deleted_by, $reason, $delete_answers) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $extra_question = $summit_sponsor->getExtraQuestionById($question_id);

            if (!$extra_question instanceof SummitSponsorExtraQuestionType)
                throw new EntityNotFoundException("Sponsor extra question not found.");

            $value = $extra_question->getValueById($value_id);
            if (is_null($value))
                throw new EntityNotFoundException("value not found");

            // serialize with badge scan ingestion, so the answers split below are the ones that get changed
            $this->repository->lockQuestion($extra_question);

            [$to_delete, $to_modify] = $this->splitAnswersUsingOption($extra_question, $value_id);

            if ((count($to_delete) + count($to_modify)) > 0 && !$delete_answers) {
                throw new ValidationException(
                    sprintf(
                        "%s collected answers use this option: %s will be permanently deleted and %s will only lose this option. Send delete_answers=true to confirm.",
                        count($to_delete) + count($to_modify),
                        count($to_delete),
                        count($to_modify)
                    )
                );
            }

            foreach ($to_delete as $answer) {
                $this->removeBadgeScanAnswer($answer);
            }

            foreach ($to_modify as [$answer, $remaining]) {
                $answer->setValue($remaining);
            }

            $label = $value->getLabel();
            $extra_question->removeValue($value);

            return SponsorExtraQuestionDeleteAuditLog::record(
                $this->audit_log_repository,
                $deleted_by,
                $summit,
                $summit_sponsor,
                SponsorExtraQuestionDeleteAuditLog::TargetOption,
                $value_id,
                $label,
                $reason,
                count($to_delete),
                count($to_modify)
            );
        });

        SponsorExtraQuestionDeleteAuditLog::emit($audit_data);
    }

    /**
     * @inheritDoc
     */
    public function getExtraQuestionValueUsage(Summit $summit, int $sponsor_id, int $question_id, int $value_id): array
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $question_id, $value_id) {
            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $extra_question = $summit_sponsor->getExtraQuestionById($question_id);

            if (!$extra_question instanceof SummitSponsorExtraQuestionType)
                throw new EntityNotFoundException("Sponsor extra question not found.");

            if (is_null($extra_question->getValueById($value_id)))
                throw new EntityNotFoundException("value not found");

            [$to_delete, $to_modify] = $this->splitAnswersUsingOption($extra_question, $value_id);

            return array_merge(
                [
                    'answers_count'    => count($to_delete) + count($to_modify),
                    'answers_to_delete' => count($to_delete),
                    'answers_to_modify' => count($to_modify),
                ],
                $this->getScanActivity($summit_sponsor)
            );
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param array $payload
     * @return SummitLeadReportSetting
     * @throws \Exception
     */
    public function addLeadReportSettings(Summit $summit, int $sponsor_id, array $payload): SummitLeadReportSetting
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $payload) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (!$summit_sponsor instanceof Sponsor)
                throw new EntityNotFoundException("Sponsor not found.");

            $lead_report_settings = LeadReportSettingsFactory::build($payload);

            $lead_report_settings->validateFor($summit, $summit_sponsor);

            $lead_report_settings->setSummit($summit);
            $summit_sponsor->setLeadReportSetting($lead_report_settings);

            return $lead_report_settings;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param array $payload
     * @return SummitLeadReportSetting
     * @throws \Exception
     */
    public function updateLeadReportSettings(Summit $summit, int $sponsor_id, array $payload): SummitLeadReportSetting
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $payload) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $former_setting = $summit->getLeadReportSettingFor($summit_sponsor);

            $lead_report_settings = LeadReportSettingsFactory::populate($former_setting, $payload);

            $lead_report_settings->validateFor($summit, $summit_sponsor);

            $summit_sponsor->setLeadReportSetting($lead_report_settings);

            return $lead_report_settings;
        });
    }

    /**
     * @param Summit $summit
     * @param int $sponsor_id
     * @param array $payload
     * @return SponsorStatistics
     * @throws \Exception
     */
    public function updateSponsorServicesStatistics(Summit $summit, int $sponsor_id, array $payload): SponsorStatistics
    {
        return $this->tx_service->transaction(function () use ($summit, $sponsor_id, $payload) {

            $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
            if (is_null($summit_sponsor))
                throw new EntityNotFoundException("Sponsor not found.");

            $statistics = $summit_sponsor->getSponsorServicesStatistics();
            if (!$statistics) {
                $statistics = SponsorServicesStatisticsFactory::build($payload);
                $summit_sponsor->setSponsorServicesStatistics($statistics);
                return $statistics;
            }
            return SponsorServicesStatisticsFactory::populate($statistics, $payload);
        });
    }

    public function bulkUpdateSponsorServicesStatistics(Summit $summit, array $payload): array
    {
        return $this->tx_service->transaction(function () use ($summit, $payload) {
            $results = [];
            foreach ($payload as $item) {
                $sponsor_id = intval($item['sponsor_id']);
                $summit_sponsor = $summit->getSummitSponsorById($sponsor_id);
                if (is_null($summit_sponsor))
                    throw new EntityNotFoundException(sprintf("Sponsor %d not found.", $sponsor_id));

                $statistics = $summit_sponsor->getSponsorServicesStatistics();
                if (!$statistics) {
                    $statistics = SponsorServicesStatisticsFactory::build($item);
                    $summit_sponsor->setSponsorServicesStatistics($statistics);
                } else {
                    SponsorServicesStatisticsFactory::populate($statistics, $item);
                }
                $results[] = $statistics;
            }
            return $results;
        });
    }
}
