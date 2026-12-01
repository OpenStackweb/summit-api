<?php namespace Tests;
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

use models\summit\SponsorshipType;
use models\summit\SummitSponsorshipType;

/**
 * Class OAuth2OAuth2SponsorshipTypeApiTest
 */
final class OAuth2OAuth2SponsorshipTypeApiTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    /**
     * @return mixed
     */
    public function testAddSponsorShipType(){
        $params = [

        ];

        $name = str_random(16).'_sponsorship';

        $data = [
            'name'  => $name,
            'label' => $name,
            'size'  => \models\summit\ISponsorshipTypeConstants::BigSize,
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "POST",
            "OAuth2SponsorshipTypeApiController@add",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $sponsorship_type = json_decode($content);
        $this->assertTrue(!is_null($sponsorship_type));
        $this->assertTrue($sponsorship_type->name == $name);
        return $sponsorship_type;
    }

    public function testGetAllSponsorShipTypes(){
        $params = [
            'filter' => 'size==Big'
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "GET",
            "OAuth2SponsorshipTypeApiController@getAll",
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
        return $page;
    }

    public function testGetSponsorShipTypeById(){
        $sponsorship_type = $this->testAddSponsorShipType();
        $params = [
            'id' => $sponsorship_type->id
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "GET",
            "OAuth2SponsorshipTypeApiController@get",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(200);
        $result = json_decode($content);
        $this->assertNotNull($result);
        $this->assertEquals($sponsorship_type->id, $result->id);
    }

    /**
     * @return mixed
     */
    public function testUpdateSponsorShipType(){
        $sponsorship_type = $this->testAddSponsorShipType();
        $params = [
            'id' => $sponsorship_type->id
        ];

        $data = [
            'order' => 1
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "PUT",
            "OAuth2SponsorshipTypeApiController@update",
            $params,
            [],
            [],
            [],
            $headers,
            json_encode($data)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $sponsorship_type = json_decode($content);
        $this->assertTrue(!is_null($sponsorship_type));
        return $sponsorship_type;
    }

    /**
     * @return mixed
     */
    public function testDeleteSponsorShipType(){
        $sponsorship_type = $this->testAddSponsorShipType();
        $params = [
            'id' => $sponsorship_type->id
        ];


        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        $response = $this->action(
            "DELETE",
            "OAuth2SponsorshipTypeApiController@delete",
            $params,
            [],
            [],
            [],
            $headers
        );

        $content = $response->getContent();
        $this->assertResponseStatus(204);
        $this->assertTrue(empty($content));

    }

    private function deleteSponsorShipType(int $sponsorship_type_id){
        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
            "CONTENT_TYPE"        => "application/json"
        ];

        return $this->action(
            "DELETE",
            "OAuth2SponsorshipTypeApiController@delete",
            ['id' => $sponsorship_type_id],
            [],
            [],
            [],
            $headers
        );
    }

    public function testDeleteSponsorShipTypeUsedBySponsorsIsRejected(){
        self::$defaultMember = self::$member;
        self::insertSummitTestData();
        try {
            // the fixture tier on the "Default" type is held by every fixture sponsor
            $sponsorship_type_id = self::$default_sponsor_ship_type->getId();
            $tier_id = self::$default_summit_sponsor_type->getId();
            $sponsors_on_type = count(self::$sponsors);
            $this->assertGreaterThan(0, $sponsors_on_type);

            $response = $this->deleteSponsorShipType($sponsorship_type_id);

            $this->assertResponseStatus(412);
            $error_response = json_decode($response->getContent());
            $this->assertStringContainsString(
                sprintf("is assigned to %d sponsor(s)", $sponsors_on_type),
                $error_response->errors[0]
            );

            self::$em->clear();
            $this->assertNotNull(self::$em->find(SponsorshipType::class, $sponsorship_type_id));
            $this->assertNotNull(self::$em->find(SummitSponsorshipType::class, $tier_id));
        } finally {
            self::clearSummitTestData();
        }
    }

    public function testDeleteSponsorShipTypeWithoutSponsorsDeletesItsTiers(){
        self::$defaultMember = self::$member;
        self::insertSummitTestData();
        try {
            // the fixture tier on the "Default2" type has no sponsors
            $sponsorship_type_id = self::$default_sponsor_ship_type2->getId();
            $tier_id = self::$default_summit_sponsor_type2->getId();

            $this->deleteSponsorShipType($sponsorship_type_id);

            $this->assertResponseStatus(204);
            self::$em->clear();
            $this->assertNull(self::$em->find(SponsorshipType::class, $sponsorship_type_id));
            // Summit_SponsorshipType.SponsorshipTypeID is ON DELETE CASCADE
            $this->assertNull(self::$em->find(SummitSponsorshipType::class, $tier_id));
        } finally {
            self::clearSummitTestData();
        }
    }
}