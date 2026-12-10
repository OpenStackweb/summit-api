<?php
namespace App\Http\Controllers;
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

use App\Models\Foundation\Main\IGroup;
use App\Models\Foundation\Summit\Locations\Banners\SummitLocationBannerConstants;
use App\Security\SummitScopes;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;
use App\Models\Foundation\Summit\Locations\SummitLocationConstants;
use App\Models\Foundation\Summit\Repositories\ISummitLocationBannerRepository;
use App\Models\Foundation\Summit\Repositories\ISummitLocationRepository;
use App\Models\Foundation\Summit\Repositories\ISummitRoomReservationRepository;
use Libs\ModelSerializers\SerializerUtils;
use App\Rules\Boolean;
use App\Services\Model\ILocationService;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Support\Facades\Validator;
use libs\utils\HTMLCleaner;
use models\exceptions\ValidationException;
use models\main\IMemberRepository;
use models\oauth2\IResourceServerContext;
use models\summit\IEventFeedbackRepository;
use models\summit\ISpeakerRepository;
use models\summit\ISummitEventRepository;
use models\summit\ISummitRepository;
use models\summit\Summit;
use models\summit\SummitAirport;
use models\summit\SummitExternalLocation;
use models\summit\SummitGeoLocatedLocation;
use models\summit\SummitHotel;
use models\summit\SummitVenue;
use models\summit\SummitVenueRoom;
use ModelSerializers\SerializerRegistry;
use services\model\ISummitService;
use utils\FilterParser;
use utils\PagingInfo;
use utils\PagingResponse;

/**
 * Class OAuth2SummitLocationsApiController
 * @package App\Http\Controllers
 */
final class OAuth2SummitLocationsApiController extends OAuth2ProtectedController
{
    /**
     * @var ISummitService
     */
    private $summit_service;

    /**
     * @var ISpeakerRepository
     */
    private $speaker_repository;

    /**
     * @var ISummitEventRepository
     */
    private $event_repository;

    /**
     * @var IEventFeedbackRepository
     */
    private $event_feedback_repository;

    /**
     * @var ISummitLocationRepository
     */
    private $location_repository;

    /**
     * @var IMemberRepository
     */
    private $member_repository;

    /**
     * @var ILocationService
     */
    private $location_service;

    /**
     * @var ISummitLocationBannerRepository
     */
    private $location_banners_repository;

    /**
     * @var ISummitRoomReservationRepository
     */
    private $reservation_repository;

    /**
     * OAuth2SummitLocationsApiController constructor.
     * @param ISummitRepository $summit_repository
     * @param ISummitEventRepository $event_repository
     * @param ISpeakerRepository $speaker_repository
     * @param IEventFeedbackRepository $event_feedback_repository
     * @param ISummitLocationRepository $location_repository
     * @param ISummitLocationBannerRepository $location_banners_repository
     * @param IMemberRepository $member_repository
     * @param ISummitRoomReservationRepository $reservation_repository
     * @param ISummitService $summit_service
     * @param ILocationService $location_service
     * @param IResourceServerContext $resource_server_context
     */
    public function __construct
    (
        ISummitRepository                $summit_repository,
        ISummitEventRepository           $event_repository,
        ISpeakerRepository               $speaker_repository,
        IEventFeedbackRepository         $event_feedback_repository,
        ISummitLocationRepository        $location_repository,
        ISummitLocationBannerRepository  $location_banners_repository,
        IMemberRepository                $member_repository,
        ISummitRoomReservationRepository $reservation_repository,
        ISummitService                   $summit_service,
        ILocationService                 $location_service,
        IResourceServerContext           $resource_server_context
    )
    {
        parent::__construct($resource_server_context);
        $this->repository = $summit_repository;
        $this->speaker_repository = $speaker_repository;
        $this->event_repository = $event_repository;
        $this->member_repository = $member_repository;
        $this->event_feedback_repository = $event_feedback_repository;
        $this->location_repository = $location_repository;
        $this->location_banners_repository = $location_banners_repository;
        $this->location_service = $location_service;
        $this->summit_service = $summit_service;
        $this->reservation_repository = $reservation_repository;
    }

    use RequestProcessor;

    use ParametrizedGetAll;

    #[OA\Get(
        path: '/api/v1/summits/all/locations/bookable-rooms/all/reservations/{id}',
        operationId: 'getReservationById',
        summary: 'Get a reservation by ID',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadBookableRoomsData,
                    SummitScopes::ReadAllSummitData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
                IGroup::SummitRoomAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Reservation ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitRoomReservation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Reservation not found'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/bookable-rooms',
        operationId: 'getBookableVenueRooms',
        summary: 'Get all bookable venue rooms for a summit',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadBookableRoomsData,
                    SummitScopes::ReadAllSummitData,
                ]
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: name, description, capacity, availability_day, attribute', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: id, name, capacity', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitBookableVenueRoomPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit not found'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/venues/all/bookable-rooms',
        operationId: 'getBookableVenueAllRooms',
        summary: 'Get all bookable venue rooms for a summit',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData,
                ]
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: name, description, capacity, availability_day, attribute', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: id, name, capacity', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitBookableVenueRoomPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit not found'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/all/reservations',
        operationId: 'getAllReservationsBySummit',
        summary: 'Get all reservations for a summit',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadAllSummitData,
                    SummitScopes::ReadSummitData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: summit_id, room_name, room_id, owner_id, owner_name, owner_email, not_owner_email, status, start_datetime, end_datetime', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: id, start_datetime, end_datetime, room_name, room_id, status, created, owner_name, owner_email', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitRoomReservationPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit not found'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/all/reservations/csv',
        operationId: 'getAllReservationsBySummitCSV',
        summary: 'Export reservations for a summit as CSV',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadAllSummitData,
                    SummitScopes::ReadSummitData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: summit_id, room_name, room_id, owner_id, owner_name, owner_email, not_owner_email, status, start_datetime, end_datetime', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: id, start_datetime, end_datetime, room_name, room_id, status, created, owner_name, owner_email', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'CSV file', content: new OA\MediaType(mediaType: 'text/csv')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit not found'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/bookable-rooms/{room_id}',
        operationId: 'getBookableVenueRoomByVenue',
        summary: 'Get a bookable venue room by venue and room ID',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadBookableRoomsData,
                    SummitScopes::ReadAllSummitData,
                ]
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitBookableVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or room not found'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/{room_id}',
        operationId: 'getBookableVenueRoom',
        summary: 'Get a bookable venue room by ID',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadBookableRoomsData,
                    SummitScopes::ReadAllSummitData,
                ]
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitBookableVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or room not found'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/{room_id}/availability/{day}',
        operationId: 'getBookableVenueRoomAvailability',
        summary: 'Get availability slots for a bookable room on a specific day',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadBookableRoomsData,
                    SummitScopes::ReadAllSummitData,
                ]
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'day', in: 'path', required: true, description: 'Day (epoch timestamp or Y-m-d format)', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or room not found'),
        ]
    )]
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/{room_id}/reservations',
        operationId: 'createBookableVenueRoomReservation',
        summary: 'Create a reservation for a bookable room',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteMyBookableRoomsReservationData,
                ]
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/CreateBookableVenueRoomReservationPayload')
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Reservation created', content: new OA\JsonContent(ref: '#/components/schemas/SummitRoomReservation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or room not found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/{room_id}/reservations/offline',
        operationId: 'createOfflineBookableVenueRoomReservation',
        summary: 'Create an offline reservation for a bookable room',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/CreateOfflineBookableVenueRoomReservationPayload')
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Offline reservation created', content: new OA\JsonContent(ref: '#/components/schemas/SummitRoomReservation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or room not found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/{room_id}/reservations/{reservation_id}',
        operationId: 'updateBookableVenueRoomReservation',
        summary: 'Update a bookable room reservation',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'reservation_id', in: 'path', required: true, description: 'Reservation ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UpdateBookableVenueRoomReservationPayload')
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Reservation updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitRoomReservation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, room or reservation not found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/{room_id}/reservations/{reservation_id}',
        operationId: 'getBookableVenueRoomReservation',
        summary: 'Get a bookable room reservation by ID',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadAllSummitData,
                    SummitScopes::ReadSummitData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'reservation_id', in: 'path', required: true, description: 'Reservation ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitRoomReservation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, room or reservation not found'),
        ]
    )]

    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/all/reservations/me',
        operationId: 'getMyBookableVenueRoomReservations',
        summary: 'Get my bookable room reservations for a summit',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadMyBookableRoomsReservationData,
                ]
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitRoomReservationPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit not found'),
            new OA\Response(response: Response::HTTP_FORBIDDEN, description: 'Not authenticated'),
        ]
    )]

    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/all/reservations/{reservation_id}',
        operationId: 'cancelMyBookableVenueRoomReservation',
        summary: 'Cancel my bookable room reservation',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteMyBookableRoomsReservationData,
                ]
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'reservation_id', in: 'path', required: true, description: 'Reservation ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Reservation cancelled', content: new OA\JsonContent(ref: '#/components/schemas/SummitRoomReservation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or reservation not found'),
            new OA\Response(response: Response::HTTP_FORBIDDEN, description: 'Not authenticated'),
        ]
    )]
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/bookable-rooms/{room_id}',
        operationId: 'updateVenueBookableRoom',
        summary: 'Update a bookable venue room',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UpdateVenueBookableRoomPayload')
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Room updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitBookableVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue or room not found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}/bookable-rooms/{room_id}',
        operationId: 'getVenueFloorBookableRoom',
        summary: 'Get a bookable venue room by floor',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadBookableRoomsData,
                    SummitScopes::ReadAllSummitData,
                ]
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitBookableVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, floor or room not found'),
        ]
    )]


    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}/bookable-rooms/{room_id}',
        operationId: 'updateVenueFloorBookableRoom',
        summary: 'Update a bookable venue room by floor',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UpdateVenueFloorBookableRoomPayload')
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Room updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitBookableVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, floor or room not found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/bookable-rooms/{room_id}',
        operationId: 'deleteVenueBookableRoom',
        summary: 'Delete a bookable venue room',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'Room deleted'),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue or room not found'),
        ]
    )]
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/bookable-rooms',
        operationId: 'addVenueBookableRoom',
        summary: 'Add a bookable room to a venue',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/AddVenueBookableRoomPayload')
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Room created', content: new OA\JsonContent(ref: '#/components/schemas/SummitBookableVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or venue not found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]

    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}/bookable-rooms',
        operationId: 'addVenueFloorBookableRoom',
        summary: 'Add a bookable room to a venue floor',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/AddVenueBookableRoomPayload')
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Room created', content: new OA\JsonContent(ref: '#/components/schemas/SummitBookableVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue or floor not found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/bookable-rooms/{room_id}/attributes/{attribute_id}',
        operationId: 'addVenueBookableRoomAttribute',
        summary: 'Add an attribute to a bookable venue room',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'attribute_id', in: 'path', required: true, description: 'Attribute ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Attribute added', content: new OA\JsonContent(ref: '#/components/schemas/SummitBookableVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, room or attribute not found'),
        ]
    )]
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/bookable-rooms/{room_id}/attributes/{attribute_id}',
        operationId: 'deleteVenueBookableRoomAttribute',
        summary: 'Remove an attribute from a bookable venue room',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'attribute_id', in: 'path', required: true, description: 'Attribute ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'Attribute removed'),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, room or attribute not found'),
        ]
    )]
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/{room_id}/reservations/{reservation_id}/refund',
        operationId: 'refundBookableVenueRoomReservation',
        summary: 'Refund a bookable room reservation',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'reservation_id', in: 'path', required: true, description: 'Reservation ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/RefundBookableVenueRoomReservationPayload')
        ),
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'Reservation refunded', content: new OA\JsonContent(ref: '#/components/schemas/SummitRoomReservation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, room or reservation not found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/bookable-rooms/{room_id}/reservations/{reservation_id}/cancel',
        operationId: 'cancelBookableVenueRoomReservation',
        summary: 'Cancel a bookable room reservation',
        tags: ['Summit Bookable Rooms'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteBookableRoomsData,
                ]
            ]
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ]
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'reservation_id', in: 'path', required: true, description: 'Reservation ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'Reservation cancelled'),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, room or reservation not found'),
        ]
    )]

    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations',
        operationId: 'getSummitLocations',
        summary: 'Get all locations for a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: class_name, name, description, address_1, address_2, zip_code, city, state, country, sold_out, is_main', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: id, name, order', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitAbstractLocationPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
        ]
    )]
    public function getLocations($summit_id)
    {

        $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
        if (is_null($summit)) return $this->error404();

        return $this->_getAll(
            function () {
                return [
                    'class_name' => ['=='],
                    'name' => ['==', '=@'],
                    'description' => ['=@'],
                    'address_1' => ['=@'],
                    'address_2' => ['=@'],
                    'zip_code' => ['==', '=@'],
                    'city' => ['==', '=@'],
                    'state' => ['==', '=@'],
                    'country' => ['==', '=@'],
                    'sold_out' => ['=='],
                    'is_main' => ['=='],
                ];
            },
            function () {
                return [
                    'class_name' => sprintf('sometimes|in:%s', implode(',', SummitLocationConstants::$valid_first_level_class_names)),
                    'name' => 'sometimes|string',
                    'description' => 'sometimes|string',
                    'address_1' => 'sometimes|string',
                    'address_2' => 'sometimes|string',
                    'zip_code' => 'sometimes|string',
                    'city' => 'sometimes|string',
                    'state' => 'sometimes|string',
                    'country' => 'sometimes|string',
                    'sold_out' => 'sometimes|boolean',
                    'is_main' => 'sometimes|boolean',
                ];
            },
            function () {
                return [
                    'id',
                    'name',
                    'order'
                ];
            },
            function ($filter) {
                return $filter;
            },
            function () {
                return SerializerRegistry::SerializerType_Public;
            },
            null,
            null,
            function ($page, $per_page, $filter, $order, $applyExtraFilters) use ($summit) {
                return $this->location_repository->getBySummit
                (
                    $summit,
                    new PagingInfo($page, $per_page),
                    call_user_func($applyExtraFilters, $filter),
                    $order
                );
            }
        );
    }

    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/venues',
        operationId: 'getSummitVenues',
        summary: 'Get all venues for a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: name, rooms_name, rooms_floor_name, floors_name, description, address_1, address_2, zip_code, city, state, country, sold_out, is_main', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: id, name, order', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenuePaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
        ]
    )]
    public function getVenues($summit_id)
    {

        $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
        if (is_null($summit)) return $this->error404();

        return $this->_getAll(
            function () {
                return [
                    'name' => ['==', '=@','@@'],
                    'rooms_name' => ['==', '=@','@@'],
                    'rooms_floor_name' =>['==', '=@','@@'],
                    'floors_name' => ['==', '=@','@@'],
                    'description' => ['=@','@@'],
                    'address_1' => ['=@'],
                    'address_2' => ['=@'],
                    'zip_code' => ['==', '=@'],
                    'city' => ['==', '=@'],
                    'state' => ['==', '=@'],
                    'country' => ['==', '=@'],
                    'sold_out' => ['=='],
                    'is_main' => ['=='],
                ];
            },
            function () {
                return [
                    'name' => 'sometimes|string',
                    'rooms_name' => 'sometimes|string',
                    'rooms_floor_name' => 'sometimes|string',
                    'floors_name' => 'sometimes|string',
                    'description' => 'sometimes|string',
                    'address_1' => 'sometimes|string',
                    'address_2' => 'sometimes|string',
                    'zip_code' => 'sometimes|string',
                    'city' => 'sometimes|string',
                    'state' => 'sometimes|string',
                    'country' => 'sometimes|string',
                    'sold_out' => 'sometimes|boolean',
                    'is_main' => 'sometimes|boolean',
                ];
            },
            function () {
                return [
                    'id',
                    'name',
                    'order'
                ];
            },
            function ($filter) {
                $filter->addFilterCondition(FilterParser::buildFilter('class_name', '==', SummitVenue::ClassName));
                return $filter;
            },
            function () {
                return SerializerRegistry::SerializerType_Public;
            },
            null,
            null,
            function ($page, $per_page, $filter, $order, $applyExtraFilters) use ($summit) {
                return $this->location_repository->getBySummit
                (
                    $summit,
                    new PagingInfo($page, $per_page),
                    call_user_func($applyExtraFilters, $filter),
                    $order
                );
            }
        );
    }

    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/venues/all/rooms',
        operationId: 'getAllSummitVenueRooms',
        summary: 'Get all venue rooms for a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: name, floor_name, venue_name, description', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: id, name, order, venue_name, floor_name', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueRoomPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
        ]
    )]
    public function getAllVenuesRooms($summit_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            return $this->_getAll(
                function () {
                    return [
                        'name' => ['==', '=@','@@'],
                        'floor_name' =>['==', '=@','@@'],
                        'venue_name' =>['==', '=@','@@'],
                        'description' => ['=@','@@'],
                    ];
                },
                function () {
                    return [
                        'name' => 'sometimes|string',
                        'floor_name' => 'sometimes|string',
                        'venue_name' => 'sometimes|string',
                        'description' => 'sometimes|string',
                    ];
                },
                function () {
                    return [
                        'id',
                        'name',
                        'order',
                        'venue_name',
                        'floor_name',
                    ];
                },
                function ($filter) {
                    return $filter;
                },
                function () {
                    return SerializerRegistry::SerializerType_Public;
                },
                null,
                null,
                function ($page, $per_page, $filter, $order, $applyExtraFilters) use ($summit) {
                    return $this->location_repository->getAllVenueRoomsBySummit
                    (
                        $summit,
                        new PagingInfo($page, $per_page),
                        call_user_func($applyExtraFilters, $filter),
                        $order
                    );
                }
            );
    }
    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/external-locations',
        operationId: 'getSummitExternalLocations',
        summary: 'Get all external locations for a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitExternalLocationPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
        ]
    )]
    public function getExternalLocations($summit_id)
    {
        return $this->processRequest(function () use ($summit_id) {

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            //locations
            $locations = [];
            foreach ($summit->getExternalLocations() as $location) {
                $locations[] = SerializerRegistry::getInstance()->getSerializer($location)->serialize();
            }

            $response = new PagingResponse
            (
                count($locations),
                count($locations),
                1,
                1,
                $locations
            );

            return $this->ok($response->toArray(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations(),
            ));

        });
    }

    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/hotels',
        operationId: 'getSummitHotels',
        summary: 'Get all hotels for a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitHotelPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
        ]
    )]
    public function getHotels($summit_id)
    {
        return $this->processRequest(function () use ($summit_id) {
            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            //locations
            $locations = [];
            foreach ($summit->getHotels() as $location) {
                $locations[] = SerializerRegistry::getInstance()->getSerializer($location)->serialize();
            }

            $response = new PagingResponse
            (
                count($locations),
                count($locations),
                1,
                1,
                $locations
            );

            return $this->ok($response->toArray(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations(),
            ));

        });
    }

    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/airports',
        operationId: 'getSummitAirports',
        summary: 'Get all airports for a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitAirportPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
        ]
    )]
    public function getAirports($summit_id)
    {
        return $this->processRequest(function () use ($summit_id) {

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            //locations
            $locations = [];
            foreach ($summit->getAirports() as $location) {
                $locations[] = SerializerRegistry::getInstance()->getSerializer($location)->serialize();
            }

            $response = new PagingResponse
            (
                count($locations),
                count($locations),
                1,
                1,
                $locations
            );

            return $this->ok($response->toArray(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations(),
            ));

        });
    }

    /**
     * @param $summit_id
     * @param $location_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/public/v1/summits/{id}/locations/{location_id}',
        operationId: 'getLocationByIdPublic',
        summary: 'Get a specific location by ID (Public)',
        tags: ['Summit Locations (Public)', 'Public'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitAbstractLocation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
        ]
    )]

    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/{location_id}',
        operationId: 'getLocationById',
        summary: 'Get a specific location by ID',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitAbstractLocation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
        ]
    )]
    public function getLocation($summit_id, $location_id)
    {
        return $this->processRequest(function() use($summit_id, $location_id) {

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $location = $summit->getLocation($location_id);
            if (is_null($location)) {
                return $this->error404();
            }
            return $this->ok(SerializerRegistry::getInstance()->getSerializer($location)->serialize
            (
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @param $location_id
     * @param bool $published
     * @return \Illuminate\Http\JsonResponse|mixed
     */
    private function _getLocationEvents($summit_id, $location_id, $published = true)
    {
        $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
        if (is_null($summit)) return $this->error404();

        $location = null;

        $current_user = $this->resource_server_context->getCurrentUser();

        if (strtolower($location_id) !== "tbd" && intval($location_id) !== 0) {
            $location = $summit->getLocation(intval($location_id));
            if (is_null($location)) return $this->error404();
        }

        return $this->_getAll(
            function () {
                return [
                    'title' => ['=@', '=='],
                    'start_date' => ['>', '<', '<=', '>=', '==','[]'],
                    'end_date' => ['>', '<', '<=', '>=', '==','[]'],
                    'speaker' => ['=@', '=='],
                    'tags' => ['=@', '=='],
                    'event_type_id' => ['=='],
                    'track_id' => ['=='],
                    'type_show_always_on_schedule' => ['=='],
                ];
            },
            function () {
                return [
                    'title' => 'sometimes|string',
                    'start_date' => 'sometimes|date_format:U|epoch_seconds',
                    'end_date' => 'sometimes|date_format:U|epoch_seconds',
                    'speaker' => 'sometimes|string',
                    'tags' =>'sometimes|string',
                    'event_type_id' =>  'sometimes|integer',
                    'track_id' => 'sometimes|integer',
                    'type_show_always_on_schedule' => ['sometimes', new Boolean],
                ];
            },
            function () {
                return [
                    'title',
                    'start_date',
                    'end_date',
                    'id',
                    'created',
                    'track_id',
                    'occupancy',
                    'track',
                    'location',
                ];
            },
            function ($filter) use($summit_id, $location, $published){
                $filter->addFilterCondition(FilterParser::buildFilter('summit_id', '==', $summit_id));

                if (!is_null($location))
                    $filter->addFilterCondition(FilterParser::buildFilter('location_id', '==', $location->getId()));

                if ($published) {
                    $filter->addFilterCondition(FilterParser::buildFilter('published', '==', 1));
                }

                return $filter;
            },
            function () use($summit, $current_user) {
                if(!is_null($current_user) && $current_user->isSummitAllowed($summit))
                    return SerializerRegistry::SerializerType_Private;

                return SerializerRegistry::SerializerType_Public;
            },
            null,
            null,
            function ($page, $per_page, $filter, $order, $applyExtraFilters) use ($location) {

                return is_null($location) ?
                    $this->event_repository->getAllByPageLocationTBD
                    (
                        new PagingInfo($page, $per_page), call_user_func($applyExtraFilters, $filter), $order
                    )
                    :
                    $this->event_repository->getAllByPage
                    (
                        new PagingInfo($page, $per_page),
                        call_user_func($applyExtraFilters, $filter),
                        $order
                    );
            }
        );
    }

    /**
     * @param $summit_id
     * @param $location_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/{location_id}/events',
        operationId: 'getLocationEvents',
        summary: 'Get events for a location',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID or "tbd"', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: title, start_date, end_date, speaker, tags, event_type_id, track_id, type_show_always_on_schedule', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: title, start_date, end_date, id, created, track_id, occupancy, track, location', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitEventPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or Location Not Found'),
        ]
    )]
    public function getLocationEvents($summit_id, $location_id)
    {
        return $this->_getLocationEvents($summit_id, $location_id, false);
    }

    /**
     * @param $summit_id
     * @param $location_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/public/v1/summits/{id}/locations/{location_id}/events/published',
        operationId: 'getLocationPublishedEventsPublic',
        summary: 'Get published events for a location (Public)',
        tags: ['Summit Locations (Public)', 'Public'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID or "tbd"', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: title, start_date, end_date, speaker, tags, event_type_id, track_id, type_show_always_on_schedule', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: title, start_date, end_date, id, created, track_id, occupancy, track, location', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitEventPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or Location Not Found'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/{location_id}/events/published',
        operationId: 'getLocationPublishedEvents',
        summary: 'Get published events for a location',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID or "tbd"', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: title, start_date, end_date, speaker, tags, event_type_id, track_id, type_show_always_on_schedule', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: title, start_date, end_date, id, created, track_id, occupancy, track, location', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitEventPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or Location Not Found'),
        ]
    )]
    public function getLocationPublishedEvents($summit_id, $location_id)
    {
        return $this->_getLocationEvents($summit_id, $location_id, true);
    }

    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/metadata',
        operationId: 'getSummitLocationsMetadata',
        summary: 'Get location metadata for a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
        ]
    )]
    public function getMetadata($summit_id)
    {
        $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
        if (is_null($summit)) return $this->error404();

        return $this->ok
        (
            $this->location_repository->getMetadata($summit)
        );
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @param $floor_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}',
        operationId: 'getVenueFloorById',
        summary: 'Get a venue floor by ID',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueFloor')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or floor Not Found'),
        ]
    )]
    public function getVenueFloor($summit_id, $venue_id, $floor_id)
    {
       return $this->processRequest(function() use($summit_id, $venue_id, $floor_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $venue = $summit->getLocation($venue_id);

            if (is_null($venue)) {
                return $this->error404();
            }

            if (!$venue instanceof SummitVenue) {
                return $this->error404();
            }

            $floor = $venue->getFloor($floor_id);

            if (is_null($floor)) {
                return $this->error404();
            }

            return $this->ok(SerializerRegistry::getInstance()->getSerializer($floor)->serialize
            (
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @param $room_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/rooms/{room_id}',
        operationId: 'getVenueRoomById',
        summary: 'Get a venue room by ID',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or room Not Found'),
        ]
    )]
    public function getVenueRoom($summit_id, $venue_id, $room_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id, $room_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $venue = $summit->getLocation($venue_id);

            if (is_null($venue)) {
                return $this->error404();
            }

            if (!$venue instanceof SummitVenue) {
                return $this->error404();
            }

            $room = $venue->getRoom($room_id);

            if (is_null($room)) {
                return $this->error404();
            }

            return $this->ok(SerializerRegistry::getInstance()->getSerializer($room)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @param $floor_id
     * @param $room_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}/rooms/{room_id}',
        operationId: 'getVenueFloorRoomById',
        summary: 'Get a room on a specific floor',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, floor, or room Not Found'),
        ]
    )]
    public function getVenueFloorRoom($summit_id, $venue_id, $floor_id, $room_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id, $floor_id , $room_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $venue = $summit->getLocation($venue_id);

            if (is_null($venue)) {
                return $this->error404();
            }

            if (!$venue instanceof SummitVenue) {
                return $this->error404();
            }

            $floor = $venue->getFloor($floor_id);

            if (is_null($floor)) {
                return $this->error404();
            }

            $room = $floor->getRoom($room_id);

            if (is_null($room)) {
                return $this->error404();
            }

            return $this->ok(SerializerRegistry::getInstance()->getSerializer($room)->serialize
            (
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    use GetAndValidateJsonPayload;
    /***
     * Add Locations Endpoints
     */

    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations',
        operationId: 'addSummitLocation',
        summary: 'Add a new location to a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Location payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/AddLocationPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Location created', content: new OA\JsonContent(ref: '#/components/schemas/SummitAbstractLocation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addLocation($summit_id)
    {
        return $this->processRequest(function() use($summit_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonPayload(SummitLocationValidationRulesFactory::build($this->getJsonData()), true);

            $location = $this->location_service->addLocation($summit, $payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($location)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/venues',
        operationId: 'addSummitVenue',
        summary: 'Add a new venue to a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Venue payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/AddVenuePayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Venue created', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenue')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addVenue($summit_id)
    {
        return $this->processRequest(function() use($summit_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitVenue::ClassName;
            $payload = $this->getJsonPayload( SummitLocationValidationRulesFactory::build($payload), true);

            $location = $this->location_service->addLocation($summit, $payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($location)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/external-locations',
        operationId: 'addSummitExternalLocation',
        summary: 'Add a new external location to a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'External location payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/AddExternalLocationPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'External location created', content: new OA\JsonContent(ref: '#/components/schemas/SummitExternalLocation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addExternalLocation($summit_id)
    {
        return $this->processRequest(function() use($summit_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitExternalLocation::ClassName;
            $payload = $this->getJsonPayload( SummitLocationValidationRulesFactory::build($payload), true);

            $location = $this->location_service->addLocation($summit, $payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($location)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/hotels',
        operationId: 'addSummitHotel',
        summary: 'Add a new hotel to a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Hotel payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/AddHotelPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Hotel created', content: new OA\JsonContent(ref: '#/components/schemas/SummitHotel')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addHotel($summit_id)
    {
        return $this->processRequest(function() use($summit_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitHotel::ClassName;
            $payload = $this->getJsonPayload( SummitLocationValidationRulesFactory::build($payload), true);

            $location = $this->location_service->addLocation($summit, $payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($location)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/airports',
        operationId: 'addSummitAirport',
        summary: 'Add a new airport to a summit',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Airport payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/AddAirportPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Airport created', content: new OA\JsonContent(ref: '#/components/schemas/SummitAirport')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addAirport($summit_id)
    {
        return $this->processRequest(function() use($summit_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitAirport::ClassName;
            $payload = $this->getJsonPayload( SummitLocationValidationRulesFactory::build($payload), true);

            $location = $this->location_service->addLocation($summit, $payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($location)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }


    /**
     * @param $summit_id
     * @param $venue_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors',
        operationId: 'addVenueFloor',
        summary: 'Add a new floor to a venue',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Floor payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/AddVenueFloorPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Floor created', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueFloor')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or venue Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addVenueFloor($summit_id, $venue_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();
            $payload = $this->getJsonPayload([
                'name' => 'required|string|max:50',
                'number' => 'required|integer',
                'description' => 'sometimes|string',
            ], true);

            $floor = $this->location_service->addVenueFloor($summit, $venue_id, $payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($floor)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/rooms',
        operationId: 'addVenueRoom',
        summary: 'Add a new room to a venue',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Room payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/AddVenueRoomPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Room created', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or venue Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addVenueRoom($summit_id, $venue_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id){
            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitVenueRoom::ClassName;
            $payload = $this->getJsonPayload( SummitLocationValidationRulesFactory::build($payload), true);

            $room = $this->location_service->addVenueRoom($summit, $venue_id, $payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($room)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}/rooms',
        operationId: 'addVenueFloorRoom',
        summary: 'Add a new room to a venue floor',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Room payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/AddVenueFloorRoomPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Room created', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or floor Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addVenueFloorRoom($summit_id, $venue_id, $floor_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id, $floor_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitVenueRoom::ClassName;
            $payload = $this->getJsonPayload( SummitLocationValidationRulesFactory::build($payload), true);

            $payload['floor_id'] = intval($floor_id);

            $room = $this->location_service->addVenueRoom($summit, $venue_id, $payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($room)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     *  Update Location Endpoints
     */

    /**
     * @param $summit_id
     * @param $location_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/{location_id}',
        operationId: 'updateSummitLocation',
        summary: 'Update a location',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Location payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateLocationPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Location updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitAbstractLocation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or Location Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateLocation($summit_id, $location_id)
    {
        return $this->processRequest(function() use($summit_id, $location_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();
            $payload = $this->getJsonData();
            $payload = $this->getJsonPayload(SummitLocationValidationRulesFactory::build($payload, true), true);


            $location = $this->location_service->updateLocation($summit, $location_id, $payload);

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($location)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}',
        operationId: 'updateSummitVenue',
        summary: 'Update a venue',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Venue payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateVenuePayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Venue updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenue')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or venue Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateVenue($summit_id, $venue_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitVenue::ClassName;
            $payload = $this->getJsonPayload(SummitLocationValidationRulesFactory::build($payload, true), true);

            $location = $this->location_service->updateLocation($summit, $venue_id, $payload);

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($location)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @param $floor_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}',
        operationId: 'updateVenueFloor',
        summary: 'Update a venue floor',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Floor payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateVenueFloorPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Floor updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueFloor')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or floor Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateVenueFloor($summit_id, $venue_id, $floor_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id, $floor_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonPayload([
                'name' => 'sometimes|string|max:50',
                'number' => 'sometimes|integer',
                'description' => 'sometimes|string',
            ], true);

            $floor = $this->location_service->updateVenueFloor($summit, $venue_id, $floor_id, $payload);

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($floor)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @param $room_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/rooms/{room_id}',
        operationId: 'updateVenueRoom',
        summary: 'Update a venue room',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Room payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateVenueRoomPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Room updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or room Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateVenueRoom($summit_id, $venue_id, $room_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id, $room_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitVenueRoom::ClassName;
            $payload = $this->getJsonPayload(SummitLocationValidationRulesFactory::build($payload, true), true);

            $room = $this->location_service->updateVenueRoom($summit, $venue_id, $room_id, $payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($room)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @param $floor_id
     * @param $room_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}/rooms/{room_id}',
        operationId: 'updateVenueFloorRoom',
        summary: 'Update a room on a specific floor',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Room payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateVenueFloorRoomPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Room updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, floor, or room Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateVenueFloorRoom($summit_id, $venue_id, $floor_id, $room_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id, $floor_id, $room_id){
            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitVenueRoom::ClassName;
            $payload =  $this->getJsonPayload(SummitLocationValidationRulesFactory::build($payload, true), true);

            if (!isset($payload['floor_id']))
                $payload['floor_id'] = intval($floor_id);

            $room = $this->location_service->updateVenueRoom($summit, $venue_id, $room_id, $payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($room)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }


    /**
     * @param $summit_id
     * @param $hotel_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/hotels/{hotel_id}',
        operationId: 'updateSummitHotel',
        summary: 'Update a hotel',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'hotel_id', in: 'path', required: true, description: 'Hotel ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Hotel payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateHotelPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Hotel updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitHotel')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or hotel Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateHotel($summit_id, $hotel_id)
    {
        return $this->processRequest(function() use($summit_id, $hotel_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitHotel::ClassName;
            $payload = $this->getJsonPayload(SummitLocationValidationRulesFactory::build($payload, true), true);

            $location = $this->location_service->updateLocation($summit, $hotel_id, $payload);

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($location)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @param $airport_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/airports/{airport_id}',
        operationId: 'updateSummitAirport',
        summary: 'Update an airport',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'airport_id', in: 'path', required: true, description: 'Airport ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Airport payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateAirportPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Airport updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitAirport')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or airport Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateAirport($summit_id, $airport_id)
    {
        return $this->processRequest(function() use($summit_id, $airport_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload['class_name'] = SummitAirport::ClassName;
            $payload = $this->getJsonPayload(SummitLocationValidationRulesFactory::build($payload, true), true);

            $location = $this->location_service->updateLocation($summit, $airport_id, $payload);

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($location)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @param $external_location_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/external-locations/{external_location_id}',
        operationId: 'updateSummitExternalLocation',
        summary: 'Update an external location',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'external_location_id', in: 'path', required: true, description: 'External location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'External location payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateExternalLocationPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'External location updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitExternalLocation')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or external location Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateExternalLocation($summit_id, $external_location_id)
    {
        return $this->processRequest(function() use($summit_id, $external_location_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();
            $payload = $this->getJsonData();
            $payload['class_name'] = SummitExternalLocation::ClassName;
            $payload = $this->getJsonPayload(SummitLocationValidationRulesFactory::build($payload, true), true);

            $location = $this->location_service->updateLocation($summit, $external_location_id, $payload);

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($location)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * Delete Location Endpoints
     */

    /**
     * @param $summit_id
     * @param $location_id
     * @return mixed
     */
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/{location_id}',
        operationId: 'deleteSummitLocation',
        summary: 'Delete a location',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'Location deleted'),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or Location Not Found'),
        ]
    )]
    public function deleteLocation($summit_id, $location_id)
    {
        return $this->processRequest(function() use($summit_id, $location_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $this->location_service->deleteLocation($summit, $location_id);

            return $this->deleted();
        });

    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @param $floor_id
     * @return mixed
     */
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}',
        operationId: 'deleteVenueFloor',
        summary: 'Delete a venue floor',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'Floor deleted'),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or floor Not Found'),
        ]
    )]
    public function deleteVenueFloor($summit_id, $venue_id, $floor_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id, $floor_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $this->location_service->deleteVenueFloor($summit, $venue_id, $floor_id);

            return $this->deleted();

        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @param $room_id
     * @return mixed
     */
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/rooms/{room_id}',
        operationId: 'deleteVenueRoom',
        summary: 'Delete a venue room',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'Room deleted'),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or room Not Found'),
        ]
    )]
    public function deleteVenueRoom($summit_id, $venue_id, $room_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id, $room_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $this->location_service->deleteVenueRoom($summit, $venue_id, $room_id);

            return $this->deleted();

        });
    }

    /**
     *  Location Banners Endpoints
     */

    /**
     * @param $summit_id
     * @param $location_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/public/v1/summits/{id}/locations/{location_id}/banners',
        operationId: 'getLocationBannersPublic',
        summary: 'Get all banners for a location',
        tags: ['Summit Locations (Public)', 'Public'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: class_name, title, content, type, enabled, start_date, end_date', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: id, title, start_date, end_date', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitLocationBannerPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or Location Not Found'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/{location_id}/banners',
        operationId: 'getLocationBanners',
        summary: 'Get all banners for a location',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter', in: 'query', required: false, description: 'Filter by: class_name, title, content, type, enabled, start_date, end_date', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order', in: 'query', required: false, description: 'Order by: id, title, start_date, end_date', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Items per page', schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitLocationBannerPaginatedResponse')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or Location Not Found'),
        ]
    )]
    public function getLocationBanners($summit_id, $location_id)
    {
        $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
        if (is_null($summit)) return $this->error404();

        $location = $summit->getLocation($location_id);
        if (is_null($location)) return $this->error404();

        return $this->_getAll(
            function(){
                return [
                    'class_name' => ['=='],
                    'title' => ['==', '=@'],
                    'content' => ['=@'],
                    'type' => ['=='],
                    'enabled' => ['=='],
                    'start_date' => ['>', '<', '<=', '>=', '==','[]'],
                    'end_date' => ['>', '<', '<=', '>=', '==','[]'],
                ];
            },
            function(){
                return [
                    'class_name' => sprintf('sometimes|in:%s', implode(',', SummitLocationBannerConstants::$valid_class_names)),
                    'title' => 'sometimes|string',
                    'content' => 'sometimes|string',
                    'type' => sprintf('sometimes|in:%s', implode(',', SummitLocationBannerConstants::$valid_types)),
                    'enabled' => 'sometimes|boolean',
                    'start_date' => 'sometimes|date_format:U|epoch_seconds',
                    'end_date' => 'sometimes|date_format:U|epoch_seconds',
                ];
            },
            function(){
                return  [
                    'id',
                    'title',
                    'start_date',
                    'end_date'
                ];
            },
            function ($filter) {
                return $filter;
            },
            function () {
                return SerializerRegistry::SerializerType_Public;
            },
            null,
            null,
            function ($page, $per_page, $filter, $order, $applyExtraFilters) use ($location) {
                return $this->location_banners_repository->getBySummitLocation($location, new PagingInfo($page, $per_page), call_user_func($applyExtraFilters, $filter), $order);
            }
        );
    }

    /**
     * @param $summit_id
     * @param $location_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/{location_id}/banners',
        operationId: 'addLocationBanner',
        summary: 'Add a banner to a location',
        tags: ['Summit Locations'],
        security: [
            ['locations_oauth2' => [SummitScopes::WriteSummitData, SummitScopes::WriteLocationsData, SummitScopes::WriteLocationBannersData]],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Banner payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/AddLocationBannerPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Banner created', content: new OA\JsonContent(ref: '#/components/schemas/SummitLocationBanner')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or Location Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addLocationBanner($summit_id, $location_id)
    {
        return $this->processRequest(function() use($summit_id, $location_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload = $this->getJsonPayload(SummitLocationBannerValidationRulesFactory::build($payload), true);

            $banner = $this->location_service->addLocationBanner
            (
                $summit,
                $location_id,
                HTMLCleaner::cleanData
                (
                    $payload, ['title', 'content']
                )
            );

            return $this->created(SerializerRegistry::getInstance()->getSerializer($banner)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @param $location_id
     * @param $banner_id
     * @return mixed
     */
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/{location_id}/banners/{banner_id}',
        operationId: 'deleteLocationBanner',
        summary: 'Delete a location banner',
        tags: ['Summit Locations'],
        security: [
            ['locations_oauth2' => [SummitScopes::WriteSummitData, SummitScopes::WriteLocationsData, SummitScopes::WriteLocationBannersData]],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'banner_id', in: 'path', required: true, description: 'Banner ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'Banner deleted'),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, location, or banner Not Found'),
        ]
    )]
    public function deleteLocationBanner($summit_id, $location_id, $banner_id)
    {

        return $this->processRequest(function() use($summit_id, $location_id, $banner_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $this->location_service->deleteLocationBanner($summit, $location_id, $banner_id);

            return $this->deleted();

        });
    }

    /**
     * @param $summit_id
     * @param $location_id
     * @param $banner_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/{location_id}/banners/{banner_id}',
        operationId: 'updateLocationBanner',
        summary: 'Update a location banner',
        tags: ['Summit Locations'],
        security: [
            ['locations_oauth2' => [SummitScopes::WriteSummitData, SummitScopes::WriteLocationsData, SummitScopes::WriteLocationBannersData]],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'banner_id', in: 'path', required: true, description: 'Banner ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Banner payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateLocationBannerPayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Banner updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitLocationBanner')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, location, or banner Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateLocationBanner($summit_id, $location_id, $banner_id)
    {
        return $this->processRequest(function() use($summit_id, $location_id, $banner_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonData();
            $payload = $this->getJsonPayload(SummitLocationBannerValidationRulesFactory::build($payload, true), true);

            $banner = $this->location_service->updateLocationBanner
            (
                $summit,
                $location_id,
                $banner_id,
                HTMLCleaner::cleanData
                (
                    $payload, ['title', 'content']
                )
            );

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($banner)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     *  Location Maps endpoints
     */


    /**
     * @param $summit_id
     * @param $location_id
     * @param $map_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/{location_id}/maps/{map_id}',
        operationId: 'getLocationMap',
        summary: 'Get a location map',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'map_id', in: 'path', required: true, description: 'Map ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitLocationMap')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, location, or map Not Found'),
        ]
    )]
    public function getLocationMap($summit_id, $location_id, $map_id)
    {
        return $this->processRequest(function() use($summit_id, $location_id, $map_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $location = $summit->getLocation($location_id);
            if (is_null($location)) {
                return $this->error404();
            }

            if (!Summit::isPrimaryLocation($location)) {
                return $this->error404();
            }

            $map = $location->getMap($map_id);
            if (is_null($map)) {
                return $this->error404();
            }

            return $this->ok(SerializerRegistry::getInstance()->getSerializer($map)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param LaravelRequest $request
     * @param $summit_id
     * @param $location_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/{location_id}/maps',
        operationId: 'addLocationMap',
        summary: 'Add a map to a location',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            description: 'Map file upload payload',
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(ref: '#/components/schemas/AddLocationMapPayload')
            )
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Map created', content: new OA\JsonContent(ref: '#/components/schemas/SummitLocationMap')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or Location Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addLocationMap(LaravelRequest $request, $summit_id, $location_id)
    {

        return $this->processRequest(function() use($request, $summit_id, $location_id){
            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $file = $request->file('file');

            if (is_null($file))
                throw new ValidationException('file is required.');

            $metadata = $request->all();

            $rules = SummitLocationImageValidationRulesFactory::build();
            // Creates a Validator instance and validates the data.
            $validation = Validator::make($metadata, $rules);

            if ($validation->fails()) {
                $messages = $validation->messages()->toArray();

                return $this->error412
                (
                    $messages
                );
            }

            $map = $this->location_service->addLocationMap
            (
                $summit,
                $location_id,
                HTMLCleaner::cleanData
                (
                    $metadata, ['description']
                ),
                $file
            );

            return $this->created(SerializerRegistry::getInstance()->getSerializer($map)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param LaravelRequest $request
     * @param $summit_id
     * @param $location_id
     * @param $map_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/{location_id}/maps/{map_id}',
        operationId: 'updateLocationMap',
        summary: 'Update a location map',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'map_id', in: 'path', required: true, description: 'Map ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            description: 'Map file update payload',
            required: false,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(ref: '#/components/schemas/UpdateLocationMapPayload')
            )
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Map updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitLocationMap')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, location, or map Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateLocationMap(LaravelRequest $request, $summit_id, $location_id, $map_id)
    {
        return $this->processRequest(function() use($request, $summit_id, $location_id, $map_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();
            $data = $request->all();
            $rules = SummitLocationImageValidationRulesFactory::build(true);
            // Creates a Validator instance and validates the data.
            $validation = Validator::make($data, $rules);

            if ($validation->fails()) {
                $messages = $validation->messages()->toArray();

                return $this->error412
                (
                    $messages
                );
            }

            $map = $this->location_service->updateLocationMap
            (
                $summit,
                $location_id,
                $map_id,
                HTMLCleaner::cleanData
                (
                    $data, ['description']
                ),
                $request->hasFile('file') ? $request->file('file') : null
            );

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($map)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param $summit_id
     * @param $location_id
     * @param $map_id
     * @return mixed
     */
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/{location_id}/maps/{map_id}',
        operationId: 'deleteLocationMap',
        summary: 'Delete a location map',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'map_id', in: 'path', required: true, description: 'Map ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'Map deleted'),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, location, or map Not Found'),
        ]
    )]
    public function deleteLocationMap($summit_id, $location_id, $map_id)
    {
        return $this->processRequest(function() use($summit_id, $location_id, $map_id){
            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();
            $this->location_service->deleteLocationMap($summit, $location_id, $map_id);
            return $this->deleted();
        });
    }

    /**
     *  Location Images endpoints
     */

    /**
     * @param $summit_id
     * @param $location_id
     * @param $image_id
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/summits/{id}/locations/{location_id}/images/{image_id}',
        operationId: 'getLocationImage',
        summary: 'Get a location image',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::ReadSummitData,
                    SummitScopes::ReadAllSummitData
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'image_id', in: 'path', required: true, description: 'Image ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/SummitLocationImage')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, location, or image Not Found'),
        ]
    )]
    public function getLocationImage($summit_id, $location_id, $image_id)
    {
        return $this->processRequest(function() use($summit_id, $location_id, $image_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $location = $summit->getLocation($location_id);
            if (is_null($location)) {
                return $this->error404();
            }

            if (!$location instanceof SummitGeoLocatedLocation) {
                return $this->error404();
            }

            $image = $location->getImage($image_id);
            if (is_null($image)) {
                return $this->error404();
            }

            return $this->ok(SerializerRegistry::getInstance()->getSerializer($image)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param LaravelRequest $request
     * @param $summit_id
     * @param $location_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/{location_id}/images',
        operationId: 'addLocationImage',
        summary: 'Add an image to a location',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            description: 'Image file upload payload',
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(ref: '#/components/schemas/AddLocationImagePayload')
            )
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Image created', content: new OA\JsonContent(ref: '#/components/schemas/SummitLocationImage')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit or Location Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addLocationImage(LaravelRequest $request, $summit_id, $location_id)
    {
        return $this->processRequest(function() use($request, $summit_id, $location_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $file = $request->file('file');
            if (is_null($file))
                throw new ValidationException('file is required.');

            $metadata = $request->all();

            $rules = SummitLocationImageValidationRulesFactory::build();
            // Creates a Validator instance and validates the data.
            $validation = Validator::make($metadata, $rules);

            if ($validation->fails()) {
                $messages = $validation->messages()->toArray();

                return $this->error412
                (
                    $messages
                );
            }

            $image = $this->location_service->addLocationImage
            (
                $summit,
                $location_id,
                HTMLCleaner::cleanData
                (
                    $metadata, ['description']
                ),
                $file
            );

            return $this->created(SerializerRegistry::getInstance()->getSerializer($image)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param LaravelRequest $request
     * @param $summit_id
     * @param $location_id
     * @param $image_id
     * @return mixed
     */
    #[OA\Put(
        path: '/api/v1/summits/{id}/locations/{location_id}/images/{image_id}',
        operationId: 'updateLocationImage',
        summary: 'Update a location image',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'image_id', in: 'path', required: true, description: 'Image ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(description: 'Image payload', required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateLocationImagePayload')),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Image updated', content: new OA\JsonContent(ref: '#/components/schemas/SummitLocationImage')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, location, or image Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function updateLocationImage(LaravelRequest $request, $summit_id, $location_id, $image_id)
    {
        return $this->processRequest(function() use($request, $summit_id, $location_id, $image_id){

            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $payload = $this->getJsonPayload(SummitLocationImageValidationRulesFactory::build(true));

            $image = $this->location_service->updateLocationImage
            (
                $summit,
                $location_id,
                $image_id,
                HTMLCleaner::cleanData
                (
                    $payload, ['description']
                ),
                $request->hasFile('file') ? $request->file('file') : null
            );

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($image)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));
        });
    }

    /**
     * @param $summit_id
     * @param $location_id
     * @param $image_id
     * @return mixed
     */
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/{location_id}/images/{image_id}',
        operationId: 'deleteLocationImage',
        summary: 'Delete a location image',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location_id', in: 'path', required: true, description: 'Location ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'image_id', in: 'path', required: true, description: 'Image ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'Image deleted'),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, location, or image Not Found'),
        ]
    )]
    public function deleteLocationImage($summit_id, $location_id, $image_id)
    {
        return $this->processRequest(function() use($summit_id, $location_id, $image_id){
            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();
            $this->location_service->deleteLocationImage($summit, $location_id, $image_id);
            return $this->deleted();
        });
    }

    /**
     * @param LaravelRequest $request
     * @param $summit_id
     * @param $venue_id
     * @param $room_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/rooms/{room_id}/image',
        operationId: 'addVenueRoomImage',
        summary: 'Add an image to a venue room',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            description: 'Room image file upload payload',
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(ref: '#/components/schemas/AddVenueRoomImagePayload')
            )
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Room image added', content: new OA\JsonContent(ref: '#/components/schemas/SummitImage')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or room Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addVenueRoomImage(LaravelRequest $request, $summit_id, $venue_id, $room_id)
    {
        return $this->processRequest(function() use($request, $summit_id, $venue_id, $room_id){

            $current_member = $this->resource_server_context->getCurrentUser();
            if (is_null($current_member)) return $this->error403();
            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $venue = $summit->getLocation($venue_id);

            if (is_null($venue)) {
                return $this->error404();
            }

            if (!$venue instanceof SummitVenue) {
                return $this->error404();
            }

            $room = $venue->getRoom($room_id);

            if (is_null($room)) {
                return $this->error404();
            }

            $file = $request->file('file');
            if (is_null($file)) {
                return $this->error412(array('file param not set!'));
            }

            $photo = $this->location_service->addRoomImage($summit, intval($venue_id), intval($room_id), $file);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($photo)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @param $room_id
     * @return mixed
     */
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/rooms/{room_id}/image',
        operationId: 'removeVenueRoomImage',
        summary: 'Remove image from a venue room',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'room_id', in: 'path', required: true, description: 'Room ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Room image removed', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueRoom')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or room Not Found'),
        ]
    )]
    public function removeVenueRoomImage($summit_id, $venue_id, $room_id)
    {
        return $this->processRequest(function() use($summit_id, $venue_id, $room_id){

            $current_member = $this->resource_server_context->getCurrentUser();
            if (is_null($current_member)) return $this->error403();
            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $venue = $summit->getLocation($venue_id);

            if (is_null($venue)) {
                return $this->error404();
            }

            if (!$venue instanceof SummitVenue) {
                return $this->error404();
            }

            $room = $venue->getRoom($room_id);

            if (is_null($room)) {
                return $this->error404();
            }

            $room = $this->location_service->removeRoomImage($summit, intval($venue_id), intval($room_id));

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($room)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param LaravelRequest $request
     * @param $summit_id
     * @param $venue_id
     * @param $floor_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}/image',
        operationId: 'addVenueFloorImage',
        summary: 'Add an image to a venue floor',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            description: 'Floor image file upload payload',
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(ref: '#/components/schemas/AddVenueFloorImagePayload')
            )
        ),
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Floor image added', content: new OA\JsonContent(ref: '#/components/schemas/SummitImage')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or floor Not Found'),
            new OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Validation error'),
        ]
    )]
    public function addVenueFloorImage(LaravelRequest $request, $summit_id, $venue_id, $floor_id)
    {
        return $this->processRequest(function() use($request, $summit_id, $venue_id, $floor_id) {

            $current_member = $this->resource_server_context->getCurrentUser();
            if (is_null($current_member)) return $this->error403();
            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $venue = $summit->getLocation($venue_id);

            if (is_null($venue)) {
                return $this->error404();
            }

            if (!$venue instanceof SummitVenue) {
                return $this->error404();
            }

            $floor = $venue->getFloor($floor_id);

            if (is_null($floor)) {
                return $this->error404();
            }

            $file = $request->file('file');
            if (is_null($file)) {
                return $this->error412(array('file param not set!'));
            }

            $photo = $this->location_service->addFloorImage($summit, intval($venue_id), intval($floor_id), $file);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($photo)->serialize
            (
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    /**
     * @param $summit_id
     * @param $venue_id
     * @param $floor_id
     * @return mixed
     */
    #[OA\Delete(
        path: '/api/v1/summits/{id}/locations/venues/{venue_id}/floors/{floor_id}/image',
        operationId: 'removeVenueFloorImage',
        summary: 'Remove image from a venue floor',
        tags: ['Summit Locations'],
        security: [
            [
                'locations_oauth2' => [
                    SummitScopes::WriteSummitData,
                    SummitScopes::WriteLocationsData
                ]
            ],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'venue_id', in: 'path', required: true, description: 'Venue ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'floor_id', in: 'path', required: true, description: 'Floor ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'expand', in: 'query', required: false, description: 'Expand related entities', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fields', in: 'query', required: false, description: 'Fields to return', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'relations', in: 'query', required: false, description: 'Relations to include', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_CREATED, description: 'Floor image removed', content: new OA\JsonContent(ref: '#/components/schemas/SummitVenueFloor')),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Summit, venue, or floor Not Found'),
        ]
    )]
    public function removeVenueFloorImage($summit_id, $venue_id, $floor_id)
    {
        return $this->processRequest(function () use($summit_id, $venue_id, $floor_id) {

            $current_member = $this->resource_server_context->getCurrentUser();
            if (is_null($current_member)) return $this->error403();
            $summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($summit_id);
            if (is_null($summit)) return $this->error404();

            $venue = $summit->getLocation($venue_id);

            if (is_null($venue)) {
                return $this->error404();
            }

            if (!$venue instanceof SummitVenue) {
                return $this->error404();
            }

            $floor = $venue->getFloor($floor_id);

            if (is_null($floor)) {
                return $this->error404();
            }

            $floor = $this->location_service->removeFloorImage($summit, intval($venue_id), intval($floor_id));

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($floor)->serialize(
                SerializerUtils::getExpand(),
                SerializerUtils::getFields(),
                SerializerUtils::getRelations()
            ));

        });
    }

    // bookable rooms

    use SummitBookableVenueRoomApi;

    /**
     * @param LaravelRequest $request
     * @param $source_summit_id
     * @param $target_summit_id
     * @return mixed
     */
    #[OA\Post(
        path: '/api/v1/summits/{id}/locations/copy/{target_summit_id}',
        operationId: 'copySummitLocations',
        summary: 'Copy locations from one summit to another',
        tags: ['Summit Locations'],
        security: [
            ['locations_oauth2' => [SummitScopes::WriteSummitData, SummitScopes::WriteLocationsData, SummitScopes::WriteLocationBannersData]],
        ],
        x: [
            'required-groups' => [
                IGroup::SuperAdmins,
                IGroup::Administrators,
                IGroup::SummitAdministrators,
            ],
        ],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Source summit ID or slug', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'target_summit_id', in: 'path', required: true, description: 'Target summit ID or slug', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: Response::HTTP_OK, description: 'Locations copied successfully'),
            new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'Source or target summit Not Found'),
        ]
    )]
    public function copy(LaravelRequest $request, $source_summit_id, $target_summit_id)
    {
        return $this->processRequest(function() use($request, $source_summit_id, $target_summit_id) {

            $source_summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($source_summit_id);
            if (is_null($source_summit)) return $this->error404();

            $target_summit = SummitFinderStrategyFactory::build($this->repository, $this->resource_server_context)->find($target_summit_id);
            if (is_null($target_summit)) return $this->error404();

            $this->location_service->copySummitLocations($source_summit, $target_summit);

            return $this->ok();
        });
    }
}
