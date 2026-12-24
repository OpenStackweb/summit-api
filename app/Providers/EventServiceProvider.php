<?php namespace App\Providers;
/**
 * Copyright 2017 OpenStack Foundation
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

use App\Events\MemberUpdated;
use App\Events\NewMember;
use App\Events\PaymentSummitRegistrationOrderConfirmed;
use App\Events\Registration\MemberDataUpdatedExternally;
use App\Events\RequestedBookableRoomReservationRefund;
use App\Events\RSVP\RSVPCreated;
use App\Events\RSVP\RSVPDeleted;
use App\Events\RSVP\RSVPUpdated;
use App\Events\ScheduleEntityLifeCycleEvent;
use App\Events\SummitAttendeeCheckInStateUpdated;
use App\Events\TicketUpdated;
use App\Http\Middleware\OAuth2BearerAccessTokenRequestValidator;
use App\Jobs\CleanMemberCacheJob;
use App\Jobs\Emails\BookableRooms\BookableRoomReservationCanceledEmail;
use App\Jobs\Emails\BookableRooms\BookableRoomReservationCreatedEmail;
use App\Jobs\Emails\BookableRooms\BookableRoomReservationPaymentConfirmedEmail;
use App\Jobs\Emails\BookableRooms\BookableRoomReservationRefundAcceptedEmail;
use App\Jobs\Emails\BookableRooms\BookableRoomReservationRefundRequestedAdminEmail;
use App\Jobs\Emails\BookableRooms\BookableRoomReservationRefundRequestedOwnerEmail;
use App\Jobs\Emails\Schedule\RSVPRegularSeatMail;
use App\Jobs\Emails\Schedule\RSVPWaitListSeatMail;
use App\Jobs\MemberAssocSummitOrders;
use App\Jobs\ProcessScheduleEntityLifeCycleEvent;
use App\Jobs\ProcessSummitAttendeeCheckInStateUpdated;
use App\Jobs\ProcessSummitOrderPaymentConfirmation;
use App\Jobs\UpdateAttendeeInfo;
use App\Jobs\UpdateIDPMemberInfo;
use App\Jobs\Utils\JobDispatcher;
use App\Listeners\QueryExecutedListener;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use LaravelDoctrine\ORM\Facades\EntityManager;
use models\main\Member;
use models\summit\RSVP;
use models\summit\SummitEvent;
use models\summit\SummitRoomReservation;
use services\model\ISummitService;

/**
 * Class EventServiceProvider
 * @package App\Providers
 */
final class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array
     */
    protected $listen = [
        QueryExecuted::class => [
            QueryExecutedListener::class,
        ]
    ];

    /**
     * Register any other events for your application.
     * @return void
     */
    public function boot()
    {
        parent::boot();

        Event::listen(\App\Events\MyScheduleAdd::class, function ($event) {

        });

        Event::listen(\App\Events\MyFavoritesAdd::class, function ($event) {
        });

        Event::listen(\App\Events\MyScheduleRemove::class, function ($event) {
        });

        Event::listen(\App\Events\MyFavoritesRemove::class, function ($event) {
        });

        Event::listen(SummitAttendeeCheckInStateUpdated::class, function($event){
            if(!$event instanceof SummitAttendeeCheckInStateUpdated) return;
            Log::debug(sprintf("EventServiceProvider::SummitAttendeeCheckInStateUpdated attendee %s", $event->getAttendeeId()));
            ProcessSummitAttendeeCheckInStateUpdated::dispatch($event->getAttendeeId())->afterResponse();
        });

        // bookable rooms events

        Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event) {
            $devEmail = env('DEV_EMAIL_TO');
            if (in_array(App::environment(), ['local', 'dev', 'testing']) && !empty($devEmail)) {
                //$event->message->setTo(explode(",", $devEmail));
            }
            return true;
        });

        Event::listen(\App\Events\BookableRoomReservationRefundAccepted::class, function ($event) {
            $repository = EntityManager::getRepository(SummitRoomReservation::class);
            $reservation = $repository->find($event->getReservationId());
            if (is_null($reservation) || !$reservation instanceof SummitRoomReservation) return;

            BookableRoomReservationRefundAcceptedEmail::dispatch($reservation);

        });

        Event::listen(\App\Events\CreatedBookableRoomReservation::class, function ($event) {
            $repository = EntityManager::getRepository(SummitRoomReservation::class);
            $reservation = $repository->find($event->getReservationId());
            if (is_null($reservation) || !$reservation instanceof SummitRoomReservation) return;

            BookableRoomReservationCreatedEmail::dispatch($reservation);
        });

        Event::listen(\App\Events\PaymentBookableRoomReservationConfirmed::class, function ($event) {
            $repository = EntityManager::getRepository(SummitRoomReservation::class);
            $reservation = $repository->find($event->getReservationId());
            if (is_null($reservation) || !$reservation instanceof SummitRoomReservation) return;

            BookableRoomReservationPaymentConfirmedEmail::dispatch($reservation);
        });

        Event::listen(RequestedBookableRoomReservationRefund::class, function ($event) {
            $repository = EntityManager::getRepository(SummitRoomReservation::class);
            $reservation = $repository->find($event->getReservationId());
            if (!$reservation instanceof SummitRoomReservation) return;

            BookableRoomReservationRefundRequestedAdminEmail::dispatch($reservation);
            BookableRoomReservationRefundRequestedOwnerEmail::dispatch($reservation);
        });

        Event::listen(\App\Events\BookableRoomReservationCanceled::class, function ($event) {
            $repository = EntityManager::getRepository(SummitRoomReservation::class);
            $reservation = $repository->find($event->getReservationId());
            if (is_null($reservation) || !$reservation instanceof SummitRoomReservation) return;
            BookableRoomReservationCanceledEmail::dispatch($reservation);
        });

        // registration

        Event::listen(PaymentSummitRegistrationOrderConfirmed::class, function ($event) {
            if (!$event instanceof PaymentSummitRegistrationOrderConfirmed) return;
            $order_id = $event->getOrderId();
            Log::debug(sprintf("EventServiceProvider::PaymentSummitRegistrationOrderConfirmed: firing ProcessSummitOrderPaymentConfirmation for order id %s", $order_id));
            ProcessSummitOrderPaymentConfirmation::dispatch($order_id);
        });

        Event::listen(NewMember::class, function ($event) {
            if (!$event instanceof NewMember) return;
            Log::debug(sprintf("EventServiceProvider::NewMember: firing NewMemberAssocSummitOrders member id %s", $event->getMemberId()));
            MemberAssocSummitOrders::dispatch($event->getMemberId());
        });

        Event::listen(MemberDataUpdatedExternally::class, function ($event) {
            if (!$event instanceof MemberDataUpdatedExternally) return;
            Log::debug(sprintf("EventServiceProvider::MemberDataUpdatedExternally: firing UpdateAttendeeInfo member id %s", $event->getMemberId()));

            $job = new UpdateAttendeeInfo($event->getMemberId());

            JobDispatcher::withDbFallback(
                job: $job,
                logContext: ['member_id' => $event->getMemberId()]
            );

            JobDispatcher::withDbFallback(
                job: new CleanMemberCacheJob($event->getMemberId()),
                logContext: ['member_id' => $event->getMemberId()]
            );

        });

        Event::listen(MemberUpdated::class, function ($event) {
            if (!$event instanceof MemberUpdated) return;
            Log::debug(sprintf("EventServiceProvider::MemberUpdated: firing UpdateIDPMemberInfo member id %s", $event->getMemberId()));

            UpdateIDPMemberInfo::dispatch
            (
                $event->getEmail(),
                $event->getFirstName(),
                $event->getLastName(),
                $event->getCompany()
            );
        });

        Event::listen(RSVPCreated::class, function ($event) {
            if (!$event instanceof RSVPCreated) return;

            $rsvp_id = $event->getRsvpId();

            $summit_event_id = $event->getEventId();

            $member_id = $event->getMemberId();

            Log::debug
            (
                sprintf
                (
                    "Event::listen RSVPCreated rsvp_id %s summit_event_id %s member_id %s",
                    $event->getRsvpId(),
                    $summit_event_id,
                    $member_id
                )
            );

            $rsvp_repository = EntityManager::getRepository(RSVP::class);

            $summit_event_repository = EntityManager::getRepository(SummitEvent::class);

            $member_repository = EntityManager::getRepository(Member::class);

            $summit_service = App::make(ISummitService::class);

            if($summit_service instanceof ISummitService){

                $member = $member_repository->find($member_id);
                $summit_event = $summit_event_repository->find($summit_event_id);

                if($summit_event instanceof SummitEvent && $member instanceof Member){
                    Log::debug
                    (
                        sprintf
                        (
                            "Event::listen RSVPCreated adding event id %s to user %s schedule",
                            $event->getEventId(),
                            $member->getId()
                        )
                    );

                    $summit_service->addEventToMemberSchedule(
                        $summit_event->getSummit(),
                        $member,
                        $summit_event_id,
                        false
                    );
                }
            }

            $rsvp = $rsvp_repository->find($rsvp_id);
            if (!$rsvp instanceof RSVP) return;

            if ($rsvp->getSeatType() == RSVP::SeatTypeRegular)
                RSVPRegularSeatMail::dispatch($rsvp);

            if ($rsvp->getSeatType() == RSVP::SeatTypeWaitList)
                RSVPWaitListSeatMail::dispatch($rsvp);
        });

        Event::listen(RSVPDeleted::class, function ($event) {
            if (!$event instanceof RSVPDeleted) return;

            $member_id = $event->getMemberId();

            $summit_event_id = $event->getEventId();

            Log::debug
            (
                sprintf
                (
                    "Event::listen RSVPDeleted summit_event_id %s member_id %s",
                    $event->getRsvpId(),
                    $summit_event_id,
                    $member_id
                )
            );

            $summit_event_repository = EntityManager::getRepository(SummitEvent::class);

            $member_repository = EntityManager::getRepository(Member::class);

            $summit_service = App::make(ISummitService::class);

            if($summit_service instanceof ISummitService) {

                $member = $member_repository->find($member_id);
                $summit_event = $summit_event_repository->find($summit_event_id);

                if ($summit_event instanceof SummitEvent && $member instanceof Member) {
                    Log::debug
                    (
                        sprintf
                        (
                            "Event::listen RSVPDeleted removing event id %s from user %s schedule",
                            $event->getEventId(),
                            $member->getId()
                        )
                    );

                    try {
                        $summit_service->removeEventFromMemberSchedule(
                            $summit_event->getSummit(),
                            $member,
                            $summit_event_id,
                            false
                        );
                    }
                    catch (\Exception $ignore) {
                        Log::debug($ignore);
                    }
                }
            }

        });

        Event::listen(RSVPUpdated::class, function ($event) {
            if (!$event instanceof RSVPUpdated) return;

            $rsvp_id = $event->getRsvpId();

            $rsvp_repository = EntityManager::getRepository(RSVP::class);

            $rsvp = $rsvp_repository->find($rsvp_id);
            if (!$rsvp instanceof RSVP) return;

            if ($rsvp->getSeatType() == RSVP::SeatTypeRegular)
                RSVPRegularSeatMail::dispatch($rsvp);

            if ($rsvp->getSeatType() == RSVP::SeatTypeWaitList)
                RSVPWaitListSeatMail::dispatch($rsvp);
        });

        Event::listen(TicketUpdated::class, function ($event) {

            if (!$event instanceof TicketUpdated) return;
            // publish profile changes to the IDP
            $attendee = $event->getAttendee();
            UpdateIDPMemberInfo::dispatch($attendee->getEmail(),
                $attendee->getFirstName(),
                $attendee->getSurname(),
                $attendee->getCompanyName());
        });

        Event::listen(ScheduleEntityLifeCycleEvent::class, function ($event) {
            if (!$event instanceof ScheduleEntityLifeCycleEvent) return;

            Log::debug(sprintf("ScheduleEntityLifeCycleEvent event %s", $event));

            JobDispatcher::withDbFallback(
                new ProcessScheduleEntityLifeCycleEvent(
                    $event->entity_operator,
                    $event->summit_id,
                    $event->entity_id,
                    $event->entity_type,
                    $event->params
                ),
                ['entity_type' => $event->entity_type, 'entity_id' => $event->entity_id]
            );
        });

        // check this one here https://github.com/laravel/framework/issues/33238#issuecomment-897063577
        Event::listen(MigrationsStarted::class, function (){
            if (config('databases.allow_disabled_pk')) {
                DB::statement('SET SESSION sql_require_primary_key=0');
            }
        });

        Event::listen(MigrationsEnded::class, function (){
            if (config('databases.allow_disabled_pk')) {
                DB::statement('SET SESSION sql_require_primary_key=1');
            }
        });

        // Doctrine migrations do not fire the Laravel migration events. The exit code is ignored
        // because a migration that fails half way may already have changed endpoints or scopes.
        Event::listen(CommandFinished::class, function (CommandFinished $event) {
            $migration_commands = [
                'doctrine:migrations:migrate',
                'doctrine:migrations:execute',
                'doctrine:migrations:rollback',
            ];
            if (!in_array($event->command, $migration_commands, true)) return;
            try {
                OAuth2BearerAccessTokenRequestValidator::flushEndpointCache();
            } catch (\Throwable $ex) {
                // do not fail the migration run, but make it visible
                Log::error($ex);
                $event->output->writeln('<error>api endpoint cache not flushed, run api-endpoints:flush-cache</error>');
            }
        });
    }
}
