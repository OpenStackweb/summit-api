<?php namespace Tests;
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
use App\Models\Foundation\Main\IGroup;
use App\Models\ResourceServer\IAccessTokenService;
use App\Models\ResourceServer\IApiEndpointRepository;
use Illuminate\Support\Facades\App;
use models\main\Group;
use models\main\LegalAgreement;
use Illuminate\Support\Facades\Config;
use Mockery;
use DateTime;
/**
 * Class OAuth2MembersApiTest
 * @package Tests
 */
final class OAuth2MembersApiTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    protected function setUp():void
    {
        $this->setCurrentGroup(IGroup::TrackChairs);
        parent::setUp();
        self::insertSummitTestData();
        self::$summit_permission_group->addMember(self::$member);
        self::$summit_permission_group->addMember(self::$member2);
        self::$em->persist(self::$summit);
        self::$em->persist(self::$summit_permission_group);
        self::$em->flush();
        self::$summit->addTrackChair(self::$member, [ self::$defaultTrack ] );
        self::$em->persist(self::$summit);
        self::$em->flush();
    }

    public function tearDown():void
    {
        try {
            self::$em->getConnection()->executeStatement("DROP TABLE IF EXISTS SiteTree");
        } catch (\Exception $e) {}
        self::clearSummitTestData();
        Mockery::close();
        parent::tearDown();
    }

    public function testGetMembers()
    {

        $params = [
            //AND FILTER
            'filter' => ['first_name=@Seba', 'last_name=@Marcet'],
            'order'  => '+first_name,-last_name'
        ];

        $headers = array("HTTP_Authorization" => " Bearer " . $this->access_token);
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getAll",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $members = json_decode($content);
        $this->assertTrue(!is_null($members));
        $this->assertResponseStatus(200);
    }

    public function testGetMemberByFullName()
    {

        $params = [
            //AND FILTER
            'filter' => ['full_name=@Seba'],
            'order'  => '+first_name,-last_name'
        ];

        $headers = array("HTTP_Authorization" => " Bearer " . $this->access_token);
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getAll",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $members = json_decode($content);
        $this->assertTrue(!is_null($members));
        $this->assertResponseStatus(200);
    }

    public function testGetMembersEmpty()
    {

        $params = [
            'filter' => ['first_name=@', 'last_name=@'],
            //AND FILTER
            'order'  => '+first_name,-last_name'
        ];

        $headers = ["HTTP_Authorization" => " Bearer " . $this->access_token];
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getAll",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(412);
    }

    public function testGetMembersByEmail()
    {
        $params = [
            'filter' => 'email=@sebastian@tipit.net',
            'order'  => '+first_name,-last_name',
            'expand' => 'groups'
        ];

        $headers  = array("HTTP_Authorization" => " Bearer " . $this->access_token);
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getAll",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $members = json_decode($content);

        $this->assertTrue(!is_null($members));
        $this->assertResponseStatus(200);
    }

    public function testGetMembersByEmail2()
    {
        $params = [
            'filter' => ['email==sean.mcginnis@gmail.com', "email_verified==0"],
        ];

        $headers  = array("HTTP_Authorization" => " Bearer " . $this->access_token);
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getAll",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $members = json_decode($content);
        $this->assertTrue(!is_null($members));
        $this->assertResponseStatus(200);
    }

    public function testGetMyMember()
    {
        $params = [
            'expand' => 'groups,track_chairs,sponsor_memberships.extra_questions'
        ];

        $headers  = array("HTTP_Authorization" => " Bearer " . $this->access_token);
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getMyMember",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $member = json_decode($content);
        $this->assertTrue(!is_null($member));
        $this->assertResponseStatus(200);
    }

    public function testGetMembersByGitHubUser()
    {
        $params = [
            'filter' => 'github_user=@smarcet',
            'order'  => '+first_name,-last_name',
            'expand' => 'groups, ccla_teams'
        ];

        $headers  = ["HTTP_Authorization" => " Bearer " . $this->access_token];
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getAll",
            $params,
            array(),
            array(),
            array(),
            $headers
        );

        $content = $response->getContent();
        $members = json_decode($content);
        $this->assertTrue(!is_null($members));
        $this->assertResponseStatus(200);
    }

    public function testAddMemberAffiliation(){
        $member_id = self::$member->getId();
        $params = [
            'member_id'      => $member_id,
        ];

        $start_datetime      = new DateTime( "2018-11-10 00:00:00");
        $start_datetime_unix = $start_datetime->getTimestamp();

        $data = [
            'is_current' => true,
            'start_date' => $start_datetime_unix,
            'job_title'  => 'test affiliation',
            'end_date'   => null,
            'organization_name' => 'test organization'
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2MembersApiController@addAffiliation",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $affiliation = json_decode($content);
        $this->assertTrue(!is_null($affiliation));
        return $affiliation;
    }

    public function testAddMyMemberAffiliation(){
        $params = [

        ];

        $start_datetime      = new DateTime( "2018-11-10 00:00:00");
        $start_datetime_unix = $start_datetime->getTimestamp();

        $data = [
            'is_current' => true,
            'start_date' => $start_datetime_unix,
            'job_title'  => 'test affiliation',
            'end_date'   => null,
            'organization_name' => 'test new organization'
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2MembersApiController@addMyAffiliation",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $affiliation = json_decode($content);
        $this->assertTrue(!is_null($affiliation));
        return $affiliation;
    }

    public function testUpdateMemberAffiliation(){
        $member_id = self::$member->getId();
        $new_affiliation = $this->testAddMemberAffiliation();
        $params = [
            'member_id'      => $member_id,
            'affiliation_id' => $new_affiliation->id,
        ];

        $data = [
            'job_title'  => 'job title update'
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2MembersApiController@updateAffiliation",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $affiliation = json_decode($content);
        $this->assertTrue(!is_null($affiliation));
        return $affiliation;
    }

    public function testDeleteMemberAffiliation(){
        $member_id = self::$member->getId();
        $new_affiliation = $this->testAddMemberAffiliation();
        $params = [
            'member_id'      => $member_id,
            'affiliation_id' => $new_affiliation->id,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "DELETE",
            "OAuth2MembersApiController@deleteAffiliation",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(204);
    }

    public function testGetMemberAffiliation()
    {
        $member_id = self::$member->getId();
        $params = [
            'member_id' => $member_id
        ];

        $headers = ["HTTP_Authorization" => " Bearer " . $this->access_token];
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getMemberAffiliations",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $affiliations = json_decode($content);
        $this->assertTrue(!is_null($affiliations));
        $this->assertResponseStatus(200);
    }

    private function createFoundationMembershipPrerequisites(): void
    {
        // Create the FoundationMembers group needed by signFoundationMembership service
        $foundationGroup = new Group();
        $foundationGroup->setCode(IGroup::FoundationMembers);
        $foundationGroup->setTitle(IGroup::FoundationMembers);
        self::$em->persist($foundationGroup);
        self::$em->flush();

        // Create the SiteTree legal document record needed by DoctrineLegalDocumentRepository
        $conn = self::$em->getConnection();
        $conn->executeStatement("CREATE TABLE IF NOT EXISTS SiteTree (
            ID INT AUTO_INCREMENT PRIMARY KEY,
            Title VARCHAR(255),
            URLSegment VARCHAR(255),
            Content TEXT,
            ClassName VARCHAR(255)
        )");
        $conn->executeStatement(
            "INSERT INTO SiteTree (Title, URLSegment, Content, ClassName) VALUES (?, ?, ?, ?)",
            [
                'The OpenStack Foundation Individual Member Agreement',
                LegalAgreement::Slug,
                'Test legal content',
                'LegalDocumentPage'
            ]
        );
    }

    public function testSignFoundationMembership(){
        $this->createFoundationMembershipPrerequisites();

        $params = [
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2MembersApiController@signFoundationMembership",
            $params,
            [],
            [],
            [],
            $headers,
            ""
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $member = json_decode($content);
        $this->assertTrue(!is_null($member));
        return $member;
    }

    public function testSignResignFoundationMembership(){
        $this->createFoundationMembershipPrerequisites();

        $params = [
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2MembersApiController@signFoundationMembership",
            $params,
            [],
            [],
            [],
            $headers,
            ""
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $member = json_decode($content);
        $this->assertTrue(!is_null($member));

        $response = $this->action(
            "DELETE",
            "OAuth2MembersApiController@resignMembership",
            $params,
            [],
            [],
            [],
            $headers,
            ""
        );

        $content = $response->getContent();
        $this->assertResponseStatus(204);
        return $member;
    }

    public function testGetMemberCompanies(){
        $params = [

        ];

        $headers = ["HTTP_Authorization" => " Bearer " . $this->access_token];
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getAllCompanies",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $companies = json_decode($content);
        $this->assertNotNull($companies);
        $this->assertEquals(2, $companies->total);
        $this->assertResponseStatus(200);
    }

    public function testGetMemberCompaniesFilterByName(){
        $params = [
            'filter' => ['company@@FN'],
            'order'  => '+company',
        ];

        $headers = ["HTTP_Authorization" => " Bearer " . $this->access_token];
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getAllCompanies",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $companies = json_decode($content);
        $this->assertTrue(!is_null($companies));
        $this->assertTrue($companies->total == 1 );
        $this->assertResponseStatus(200);
    }

    public function testGetMemberById(){
        // getById exists only on the public route, which the directory flag turns off by default
        Config::set('members.public_directory_enabled', true);
        $params = [
            'member_id' => self::$member->getId(),
        ];

        $headers = ["HTTP_Authorization" => " Bearer " . $this->access_token];
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getById",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $member = json_decode($content);
        $this->assertNotNull($member);
        $this->assertEquals(self::$member->getId(), $member->id);
    }

    // GET /api/v1/members/{member_id}: action() resolves getById to the public route, so the protected one is called by its url.

    public function testGetMemberByIdProtectedGivesAdminsTheEmailAndIdpId(){
        $response = $this->call(
            "GET",
            "/api/v1/members/" . self::$member2->getId(),
            [],
            [],
            [],
            ["HTTP_Authorization" => " Bearer " . $this->access_token]
        );

        $this->assertResponseStatus(200);
        $member = json_decode($response->getContent());
        $this->assertNotNull($member);
        $this->assertEquals(self::$member2->getId(), $member->id);
        $this->assertEquals(self::$member2->getEmail(), $member->email);
        $this->assertEquals(self::$member2->getUserExternalId(), $member->user_external_id);
    }

    public function testGetMemberByIdProtectedNotFound(){
        $response = $this->call(
            "GET",
            "/api/v1/members/0",
            [],
            [],
            [],
            ["HTTP_Authorization" => " Bearer " . $this->access_token]
        );

        $this->assertResponseStatus(404);
        // the controller's 404, not the framework's for a missing route
        $this->assertEquals('Entity Not Found.', json_decode($response->getContent())->message ?? null);
    }

    public function testGetMemberByIdProtectedIsForAdminsOnly(){
        $endpoint = App::make(IApiEndpointRepository::class)
            ->getApiEndpointByUrlAndMethod('/api/v1/members/{member_id}', 'GET');
        $this->assertNotNull($endpoint);
        $groups = [];
        foreach ($endpoint->getAuthzGroups() as $group) {
            $groups[] = $group->getSlug();
        }
        sort($groups);
        $expected = [IGroup::Administrators, IGroup::SummitAdministrators, IGroup::SuperAdmins];
        sort($expected);
        $this->assertEquals($expected, $groups);
    }

    public function testGetMemberByIdProtectedDeniesNonAdmins(){
        // the persisted group is already track-chairs (setUp); the token's administrator groups are replaced too
        self::$service = new AccessTokenServiceStub([['slug' => IGroup::TrackChairs]]);
        App::singleton(IAccessTokenService::class, function () { return self::$service; });
        self::$service->setUserId(self::$member->getUserExternalId());
        self::$service->setUserExternalId(self::$member->getUserExternalId());
        self::$service->setUserEmail(self::$member->getEmail());
        self::$service->setUserFirstName(self::$member->getFirstName());
        self::$service->setUserLastName(self::$member->getLastName());

        $this->call(
            "GET",
            "/api/v1/members/" . self::$member2->getId(),
            [],
            [],
            [],
            ["HTTP_Authorization" => " Bearer " . $this->access_token]
        );

        $this->assertResponseStatus(403);
    }

    public function testUpdateMyMember(){
        $params = [];

        $data = [
            'shirt_size' => 'Large',
            'display_on_site' => true,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2MembersApiController@updateMyMember",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $member = json_decode($content);
        $this->assertNotNull($member);
    }

    public function testGetMyMemberAffiliations(){
        // add an affiliation first
        $this->testAddMyMemberAffiliation();

        $params = [];

        $headers = ["HTTP_Authorization" => " Bearer " . $this->access_token];
        $response = $this->action(
            "GET",
            "OAuth2MembersApiController@getMyMemberAffiliations",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $affiliations = json_decode($content);
        $this->assertNotNull($affiliations);
        $this->assertGreaterThan(0, $affiliations->total);
    }

    public function testUpdateMyAffiliation(){
        $affiliation = $this->testAddMyMemberAffiliation();

        $params = [
            'affiliation_id' => $affiliation->id,
        ];

        $data = [
            'job_title' => 'updated job title',
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2MembersApiController@updateMyAffiliation",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $affiliation = json_decode($content);
        $this->assertNotNull($affiliation);
    }

    public function testDeleteMyAffiliation(){
        $affiliation = $this->testAddMyMemberAffiliation();

        $params = [
            'affiliation_id' => $affiliation->id,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "DELETE",
            "OAuth2MembersApiController@deleteMyAffiliation",
            $params,
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(204);
    }

    public function testDeleteRSVP(){
        // RSVP data is not part of test fixtures; create member context and expect 404 for non-existent RSVP
        $params = [
            'member_id' => self::$member->getId(),
            'rsvp_id'   => 0,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "DELETE",
            "OAuth2MembersApiController@deleteRSVP",
            $params,
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(404);
    }

    public function testSignCommunityMembership(){
        // Create the CommunityMembers group needed by the service
        $communityGroup = new Group();
        $communityGroup->setCode(IGroup::CommunityMembers);
        $communityGroup->setTitle(IGroup::CommunityMembers);
        self::$em->persist($communityGroup);
        self::$em->flush();

        $params = [];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2MembersApiController@signCommunityMembership",
            $params,
            [],
            [],
            [],
            $headers,
            ""
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $member = json_decode($content);
        $this->assertNotNull($member);
    }

    public function testSignIndividualMembership(){
        $params = [];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"       => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2MembersApiController@signIndividualMembership",
            $params,
            [],
            [],
            [],
            $headers,
            ""
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $member = json_decode($content);
        $this->assertNotNull($member);
    }

    private const PublicMemberRoutes = [
        '/api/public/v1/members',
        '/api/public/v1/members/all/companies',
    ];

    private function publicMemberRoutes(): array
    {
        return array_merge(self::PublicMemberRoutes, ['/api/public/v1/members/' . self::$member->getId()]);
    }

    /**
     * Loads config/members.php with $name absent from every source env() reads
     * (putenv, $_ENV, $_SERVER), then puts back whatever the environment held.
     */
    private static function loadMembersConfigWithoutEnv(string $name): array
    {
        $saved_getenv = getenv($name);
        $had_env = array_key_exists($name, $_ENV);
        $saved_env = $_ENV[$name] ?? null;
        $had_server = array_key_exists($name, $_SERVER);
        $saved_server = $_SERVER[$name] ?? null;

        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
        try {
            return require config_path('members.php');
        } finally {
            if ($saved_getenv !== false) putenv("{$name}={$saved_getenv}");
            if ($had_env) $_ENV[$name] = $saved_env;
            if ($had_server) $_SERVER[$name] = $saved_server;
        }
    }

    public function testPublicMemberDirectoryIsOffWhenTheFlagIsUnset()
    {
        $defaults = self::loadMembersConfigWithoutEnv('PUBLIC_MEMBER_DIRECTORY_ENABLED');
        $this->assertFalse($defaults['public_directory_enabled']);

        Config::set('members.public_directory_enabled', $defaults['public_directory_enabled']);

        foreach ($this->publicMemberRoutes() as $route) {
            $response = $this->call('GET', $route);
            $this->assertEquals(404, $response->getStatusCode(), $route);
        }
    }

    public function testPublicMemberDirectoryIsOffWhenTheFlagIsFalse()
    {
        Config::set('members.public_directory_enabled', false);

        foreach ($this->publicMemberRoutes() as $route) {
            $response = $this->call('GET', $route, ['filter' => ['first_name==' . self::$member->getFirstName()]]);
            $this->assertEquals(404, $response->getStatusCode(), $route);
            $this->assertStringNotContainsString(self::$member->getFirstName(), $response->getContent(), $route);
        }
    }

    public function testPublicMemberDirectoryWorksWhenTheFlagIsTrue()
    {
        Config::set('members.public_directory_enabled', true);

        foreach ($this->publicMemberRoutes() as $route) {
            $response = $this->call('GET', $route);
            $this->assertEquals(200, $response->getStatusCode(), $route . ' ' . $response->getContent());
        }

        $response = $this->call('GET', '/api/public/v1/members/' . self::$member->getId());
        $this->assertEquals(self::$member->getId(), json_decode($response->getContent())->id);
    }

    public function testGetMemberCompaniesWithAccessToken()
    {
        Config::set('members.public_directory_enabled', false);

        $response = $this->call(
            'GET',
            '/api/v1/members/all/companies',
            ['filter' => ['company@@FN'], 'order' => '+company'],
            [],
            [],
            $this->getAuthHeaders()
        );

        $this->assertEquals(200, $response->getStatusCode(), $response->getContent());
        $companies = json_decode($response->getContent());
        $this->assertEquals(1, $companies->total);
        $this->assertEquals('FNTECH', $companies->data[0]->company);
    }

    public function testGetMemberCompaniesWithoutAccessTokenIsRejected()
    {
        $response = $this->call('GET', '/api/v1/members/all/companies');

        // the bearer token validator refuses a request without a token as invalid_request
        $this->assertEquals(400, $response->getStatusCode(), $response->getContent());
    }

    private function getMembersWithToken(array $filter): \Illuminate\Testing\TestResponse
    {
        return $this->call(
            'GET',
            '/api/v1/members',
            ['filter' => $filter, 'per_page' => 5],
            [],
            [],
            $this->getAuthHeaders()
        );
    }

    public function testGetMembersBySeveralIds()
    {
        $ids = [self::$member->getId(), self::$member2->getId()];

        $response = $this->getMembersWithToken(['id==' . implode('||', $ids)]);

        $this->assertEquals(200, $response->getStatusCode(), $response->getContent());
        $page = json_decode($response->getContent());
        $this->assertEquals(2, $page->total);
        $returned = array_map(fn($m) => $m->id, $page->data);
        sort($returned);
        sort($ids);
        $this->assertEquals($ids, $returned);
    }

    public function testGetMembersByOneId()
    {
        $response = $this->getMembersWithToken(['id==' . self::$member2->getId()]);

        $this->assertEquals(200, $response->getStatusCode(), $response->getContent());
        $page = json_decode($response->getContent());
        $this->assertEquals(1, $page->total);
        $this->assertEquals(self::$member2->getId(), $page->data[0]->id);
    }

    public function testGetMembersByUnknownIdIsEmpty()
    {
        $response = $this->getMembersWithToken(['id==999999999']);

        $this->assertEquals(200, $response->getStatusCode(), $response->getContent());
        $this->assertEquals(0, json_decode($response->getContent())->total);
    }

    public function testGetMembersByNonIntegerIdIsRejected()
    {
        $response = $this->getMembersWithToken(['id==abc']);

        $this->assertEquals(412, $response->getStatusCode(), $response->getContent());
        // rejected by the integer rule, not because id is an unknown filter
        $this->assertStringNotContainsString('is not allowed', $response->getContent());
    }

    public function testGetMembersReturnsTheShowBioSettingAndTheCompanyToAdmins()
    {
        self::$member2->setPublicProfileShowBio(false);
        self::$em->persist(self::$member2);
        self::$em->flush();

        $response = $this->getMembersWithToken(['id==' . self::$member->getId() . '||' . self::$member2->getId()]);

        $this->assertEquals(200, $response->getStatusCode(), $response->getContent());
        $by_id = [];
        foreach (json_decode($response->getContent())->data as $m) $by_id[$m->id] = $m;

        // the test token carries the administrators group, so the admin serializer answers
        $shown = $by_id[self::$member->getId()];
        $hidden = $by_id[self::$member2->getId()];
        $this->assertTrue(property_exists($shown, 'email'));
        $this->assertTrue($shown->public_profile_show_bio);
        $this->assertFalse($hidden->public_profile_show_bio);
        // the admin answer does not mask the company: the caller decides with the setting
        $this->assertEquals('Tipit', $shown->company);
        $this->assertEquals('FNTECH', $hidden->company);
    }

    public function testGetMembersReturnsTheShowBioSettingAndTheCompanyToAServiceToken()
    {
        self::$member2->setPublicProfileShowBio(false);
        self::$em->persist(self::$member2);
        self::$em->flush();
        // a client-credentials token with no user, as attendee-networking-api sends
        App::singleton(IAccessTokenService::class, AccessTokenServiceStub2::class);

        $response = $this->getMembersWithToken(['id==' . self::$member2->getId()]);

        $this->assertEquals(200, $response->getStatusCode(), $response->getContent());
        $page = json_decode($response->getContent());
        $this->assertEquals(1, $page->total);
        $hidden = $page->data[0];
        // with no user on the token, only the service branch picks the admin serializer
        $this->assertTrue(property_exists($hidden, 'email'));
        $this->assertFalse($hidden->public_profile_show_bio);
        $this->assertEquals('FNTECH', $hidden->company);
    }

    public function testPublicMemberLookupStillHidesTheCompanyWhenTheBioIsHidden()
    {
        Config::set('members.public_directory_enabled', true);
        self::$member2->setPublicProfileShowBio(false);
        self::$em->persist(self::$member2);
        self::$em->flush();

        // no fields projection: the default public answer must not carry the setting
        $response = $this->call(
            'GET',
            '/api/public/v1/members/' . self::$member2->getId(),
            ['relations' => 'none']
        );

        $this->assertEquals(200, $response->getStatusCode(), $response->getContent());
        $member = json_decode($response->getContent());
        $this->assertSame('', $member->company);
        $this->assertFalse(property_exists($member, 'public_profile_show_bio'));
    }

    public function testPublicMemberListFiltersByIdAndHidesTheCompanyWhenTheBioIsHidden()
    {
        Config::set('members.public_directory_enabled', true);
        self::$member2->setPublicProfileShowBio(false);
        self::$em->persist(self::$member2);
        self::$em->flush();

        $response = $this->call(
            'GET',
            '/api/public/v1/members',
            ['filter' => ['id==' . self::$member2->getId()], 'per_page' => 5, 'relations' => 'none']
        );

        $this->assertEquals(200, $response->getStatusCode(), $response->getContent());
        $page = json_decode($response->getContent());
        $this->assertEquals(1, $page->total);
        $member = $page->data[0];
        $this->assertEquals(self::$member2->getId(), $member->id);
        $this->assertSame('', $member->company);
        $this->assertFalse(property_exists($member, 'public_profile_show_bio'));
        $this->assertFalse(property_exists($member, 'email'));
    }
}
