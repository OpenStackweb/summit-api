<?php namespace Tests;
/*
 * Copyright 2022 OpenStack Foundation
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
use Illuminate\Http\UploadedFile;
use Mockery;
use models\summit\ISponsorshipTypeConstants;
use models\summit\SponsorshipType;
use models\summit\SummitSponsorship;
use models\summit\SummitSponsorshipType;

/**
 * Class OAuth2SummitSponsorshipTypeApiControllerTest
 * @package Tests
 */
final class OAuth2SummitSponsorshipTypeApiControllerTest
    extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    private static $testSponsorshipType;

    public function createApplication()
    {
        $app = parent::createApplication();

        $fileUploaderMock = Mockery::mock(\App\Http\Utils\IFileUploader::class)
            ->shouldIgnoreMissing();

        $fileUploaderMock->shouldReceive('build')->andReturn(new \models\main\File());

        $app->instance(\App\Http\Utils\IFileUploader::class, $fileUploaderMock);

        return $app;
    }

    protected function setUp(): void
    {
        $this->setCurrentGroup(IGroup::TrackChairs);
        parent::setUp();
        self::$defaultMember = self::$member;
        self::insertSummitTestData();

        // Create a sponsorship type NOT yet assigned to the summit
        self::$testSponsorshipType = new SponsorshipType();
        self::$testSponsorshipType->setName("TestUnassigned");
        self::$testSponsorshipType->setSize(ISponsorshipTypeConstants::MediumSize);
        self::$em->persist(self::$testSponsorshipType);
        self::$em->flush();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    public function testAdd(){

        $params = [
            'id' => self::$summit->getId(),
            'expand' => 'type',
        ];

        $data = [
            'widget_title' => 'test',
            'lobby_template' => SummitSponsorshipType::LobbyTemplate_BigImages,
            'event_page_template' => SummitSponsorshipType::EventPageTemplate_HorizontalImages,
            'sponsor_page_use_disqus_widget' => false,
            'sponsor_page_use_live_event_widget' => true,
            'sponsor_page_use_schedule_widget' => false,
            'sponsor_page_use_banner_widget' => true,
            'type_id' => self::$testSponsorshipType->getId(),
            'is_public' => false,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitSponsorshipTypeApiController@add",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $summit_sponsorship_type = json_decode($content);
        $this->assertTrue(!is_null($summit_sponsorship_type));
        $this->assertTrue($summit_sponsorship_type->widget_title === 'test');
        $this->assertTrue(property_exists($summit_sponsorship_type, 'type'));
        $this->assertTrue($summit_sponsorship_type->is_public === false);
    }

    public function testUpdate(){
        $params = [
            'id' => self::$summit->getId(),
            'expand' => 'type',
        ];

        $data = [
            'widget_title' => 'test',
            'lobby_template' => SummitSponsorshipType::LobbyTemplate_BigImages,
            'event_page_template' => SummitSponsorshipType::EventPageTemplate_HorizontalImages,
            'sponsor_page_use_disqus_widget' => false,
            'sponsor_page_use_live_event_widget' => true,
            'sponsor_page_use_schedule_widget' => false,
            'sponsor_page_use_banner_widget' => true,
            'type_id' => self::$testSponsorshipType->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitSponsorshipTypeApiController@add",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $summit_sponsorship_type = json_decode($content);
        $this->assertTrue(!is_null($summit_sponsorship_type));
        $this->assertTrue($summit_sponsorship_type->widget_title === 'test');
        $this->assertTrue(property_exists($summit_sponsorship_type, 'type'));
        $this->assertTrue($summit_sponsorship_type->is_public === true);

        $params = [
            'id' => self::$summit->getId(),
            'type_id' => $summit_sponsorship_type->id,
            'expand' => 'type',
        ];

        $data = [
            'widget_title' => 'test update',
            'order' => 1,
            'is_public' => false,
        ];

        $response = $this->action(
            "PUT",
            "OAuth2SummitSponsorshipTypeApiController@update",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $summit_sponsorship_type = json_decode($content);
        $this->assertTrue(!is_null($summit_sponsorship_type));
        $this->assertTrue($summit_sponsorship_type->widget_title === 'test update');
        $this->assertTrue($summit_sponsorship_type->order === 1);
        $this->assertTrue($summit_sponsorship_type->is_public === false);
    }

    public function testDelete(){

        $params = [
            'id' => self::$summit->getId(),
            'expand' => 'type',
        ];

        $data = [
            'widget_title' => 'test',
            'lobby_template' => SummitSponsorshipType::LobbyTemplate_BigImages,
            'event_page_template' => SummitSponsorshipType::EventPageTemplate_HorizontalImages,
            'sponsor_page_use_disqus_widget' => false,
            'sponsor_page_use_live_event_widget' => true,
            'sponsor_page_use_schedule_widget' => false,
            'sponsor_page_use_banner_widget' => true,
            'type_id' => self::$testSponsorshipType->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitSponsorshipTypeApiController@add",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $summit_sponsorship_type = json_decode($content);

        $params = [
            'id' => self::$summit->getId(),
            'expand' => 'type',
            'type_id' => $summit_sponsorship_type->id
        ];

        $response = $this->action(
            "DELETE",
            "OAuth2SummitSponsorshipTypeApiController@delete",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(204);

    }

    public function testDeleteTierInUseIsRejected(){
        // every fixture sponsor gets one sponsorship on the default tier
        $tier_id = self::$default_summit_sponsor_type->getId();
        $sponsors_on_tier = count(self::$sponsors);
        $this->assertGreaterThan(0, $sponsors_on_tier);

        $params = [
            'id' => self::$summit->getId(),
            'type_id' => $tier_id,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "DELETE",
            "OAuth2SummitSponsorshipTypeApiController@delete",
            $params,
            [],
            [],
            [],
            $headers
        );

        $this->assertResponseStatus(412);
        $error_response = json_decode($response->getContent());
        $this->assertStringContainsString(
            sprintf("is assigned to %d sponsor(s)", $sponsors_on_tier),
            $error_response->errors[0]
        );

        self::$em->clear();
        $this->assertNotNull(self::$em->find(SummitSponsorshipType::class, $tier_id));
        $this->assertCount(
            $sponsors_on_tier,
            self::$em->getRepository(SummitSponsorship::class)->findBy(['type' => $tier_id])
        );
    }

    public function testGetById(){
        $params = [
            'id' => self::$summit->getId(),
            'expand' => 'type',
        ];

        $data = [
            'widget_title' => 'test',
            'lobby_template' => SummitSponsorshipType::LobbyTemplate_BigImages,
            'event_page_template' => SummitSponsorshipType::EventPageTemplate_HorizontalImages,
            'sponsor_page_use_disqus_widget' => false,
            'sponsor_page_use_live_event_widget' => true,
            'sponsor_page_use_schedule_widget' => false,
            'sponsor_page_use_banner_widget' => true,
            'type_id' => self::$testSponsorshipType->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitSponsorshipTypeApiController@add",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $summit_sponsorship_type = json_decode($content);

        $params = [
            'id' => self::$summit->getId(),
            'expand' => 'type',
            'type_id' => $summit_sponsorship_type->id
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitSponsorshipTypeApiController@get",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $summit_sponsorship_type = json_decode($content);

        $this->assertTrue(!is_null($summit_sponsorship_type));
        $this->assertTrue($summit_sponsorship_type->widget_title === 'test');
        $this->assertTrue(property_exists($summit_sponsorship_type, 'type'));
    }

    public function testGetAllBySummitId(){

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $params = [
            'id' => self::$summit->getId(),
            'expand' => 'type',
            'order' => 'order'
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitSponsorshipTypeApiController@getAllBySummit",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $page = json_decode($content);
        $this->assertTrue(!is_null($page));
        $this->assertNotEmpty($page->data);
    }

    public function testGetAllBySummitIdFilterByIsPublic(){

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        // the summit fixture already has 2 default sponsorship types, both public by default
        $params = [
            'id' => self::$summit->getId(),
        ];

        $data = [
            'type_id' => self::$testSponsorshipType->getId(),
            'is_public' => false,
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitSponsorshipTypeApiController@add",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $this->assertResponseStatus(201);
        $new_type = json_decode($response->getContent());
        $this->assertTrue($new_type->is_public === false);

        $params = [
            'id' => self::$summit->getId(),
            'filter' => 'is_public==false',
        ];

        $response = $this->action(
            "GET",
            "OAuth2SummitSponsorshipTypeApiController@getAllBySummit",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);

        $page = json_decode($content);
        $this->assertTrue(!is_null($page));
        $this->assertEquals(1, $page->total);
        $this->assertEquals($new_type->id, $page->data[0]->id);
    }

    public function testAddBadgeImage(){

        $params = [
            'id' => self::$summit->getId(),
            'expand' => 'type',
        ];

        $data = [
            'widget_title' => 'test',
            'lobby_template' => SummitSponsorshipType::LobbyTemplate_BigImages,
            'event_page_template' => SummitSponsorshipType::EventPageTemplate_HorizontalImages,
            'sponsor_page_use_disqus_widget' => false,
            'sponsor_page_use_live_event_widget' => true,
            'sponsor_page_use_schedule_widget' => false,
            'sponsor_page_use_banner_widget' => true,
            'type_id' => self::$testSponsorshipType->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitSponsorshipTypeApiController@add",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $summit_sponsorship_type = json_decode($content);

        $params = [
            'id' => self::$summit->getId(),
            "type_id" => $summit_sponsorship_type->id
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitSponsorshipTypeApiController@addBadgeImage",
            $params,
            [],
            [],
            [
                'file' => UploadedFile::fake()->image('image.svg'),
            ],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $file = json_decode($content);
        $this->assertTrue(!is_null($file));
    }

    public function testDeleteBadgeImage(){
        $params = [
            'id' => self::$summit->getId(),
            'expand' => 'type',
        ];

        $data = [
            'widget_title' => 'test',
            'lobby_template' => SummitSponsorshipType::LobbyTemplate_BigImages,
            'event_page_template' => SummitSponsorshipType::EventPageTemplate_HorizontalImages,
            'sponsor_page_use_disqus_widget' => false,
            'sponsor_page_use_live_event_widget' => true,
            'sponsor_page_use_schedule_widget' => false,
            'sponsor_page_use_banner_widget' => true,
            'type_id' => self::$testSponsorshipType->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitSponsorshipTypeApiController@add",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $summit_sponsorship_type = json_decode($content);

        $params = [
            'id' => self::$summit->getId(),
            "type_id" => $summit_sponsorship_type->id
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SummitSponsorshipTypeApiController@addBadgeImage",
            $params,
            [],
            [],
            [
                'file' => UploadedFile::fake()->image('image.svg'),
            ],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $file = json_decode($content);
        $this->assertTrue(!is_null($file));

        $this->action(
            "DELETE",
            "OAuth2SummitSponsorshipTypeApiController@removeBadgeImage",
            $params,
            [],
            [],
            [
            ],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(204);
    }
}