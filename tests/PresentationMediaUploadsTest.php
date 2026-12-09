<?php namespace Tests;
/**
 * Copyright 2020 OpenStack Foundation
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

use App\Models\Foundation\Summit\Factories\PresentationMediaUploadFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use LaravelDoctrine\ORM\Facades\EntityManager;
use models\summit\SummitMediaFileType;
use Doctrine\Persistence\ObjectRepository;
use models\summit\Presentation;
use models\summit\SummitMediaUploadType;
/**
 * Class PresentationMediaUploadsTest
 */
class PresentationMediaUploadsTest
    extends ProtectedApiTestCase
{
    use InsertSummitTestData;
    /**
     * @var ObjectRepository
     */
    static $media_file_type_repository;

    /**
     * @var Presentation
     */
    static $presentation;

    /**
     * @var SummitMediaUploadType
     */
    static $media_upload_type;

    protected function setUp():void
    {
        parent::setUp();
        self::$media_file_type_repository = EntityManager::getRepository(SummitMediaFileType::class);
        self::insertSummitTestData();

        // Built here rather than read from the repository: insertSummitTestData() opens with
        // DELETE FROM SummitMediaFileType, so anything fetched before it is a detached row by
        // the time we flush. It cannot reuse self::$default_media_file_type either - that one
        // carries ".PDF", and SummitMediaUploadType::isValidExtension() compares
        // strtoupper($ext) against explode('|', ...), so a leading dot never matches.
        $media_file_type = new SummitMediaFileType();
        $media_file_type->setName("PNG_".rand(1, 100));
        $media_file_type->setDescription("PNG");
        $media_file_type->setAllowedExtensions("PNG");
        self::$em->persist($media_file_type);

        self::$media_upload_type = new SummitMediaUploadType();
        self::$media_upload_type->setType($media_file_type);
        self::$media_upload_type->setName('TEST');
        self::$media_upload_type->setDescription("TEST");
        self::$media_upload_type->setMaxSize(2048);
        self::$media_upload_type->setMinUploadsQty(2);
        self::$media_upload_type->setMaxUploadsQty(4);
        self::$media_upload_type->setPrivateStorageType(\App\Models\Utils\IStorageTypesConstants::Local);
        // Local, not Swift: serializing public_url builds a download strategy for whatever the
        // type declares, and the Swift one needs an authUrl that neither this container nor CI
        // provides. The assertion is about public_url being serialized at all, not about which
        // backend serves it.
        self::$media_upload_type->setPublicStorageType(\App\Models\Utils\IStorageTypesConstants::Local);

        self::$presentation = new Presentation();
        $event_types = self::$summit->getEventTypes();
        self::$presentation->setTitle("TEST PRESENTATION");
        self::$presentation->setType($event_types[0]);
        self::$summit->addEvent(self::$presentation);
        self::$media_upload_type->addPresentationType($event_types[0]);
        self::$summit->addMediaUploadType(self::$media_upload_type);
        self::$em->persist(self::$summit);
        self::$em->flush();
    }

    protected function tearDown():void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    public function testAddMediaUpload(){
        $params = [

            'id' => self::$summit->getId(),
            'presentation_id' => self::$presentation->getId(),
            'expand' => 'media_upload_type,media_upload_type.type',
        ];

        $headers = [

            "HTTP_Authorization" => " Bearer " . $this->access_token,
         //   "CONTENT_TYPE" => "multipart/form-data; boundary=----WebKitFormBoundaryBkSYnzBIiFtZu4pb"
        ];

        $payload = [
            'media_upload_type_id' => self::$media_upload_type->getId(),
            'filepath' => 'upload/video-mp4/2020-10-41/OpenDev 2020- Hardware Automation_ab8dbdb02b52fea11b7e3e5e80c63086.mp4'
        ];

        $response = $this->action
        (
            "POST",
            "OAuth2PresentationApiController@addPresentationMediaUpload",
            $params,
            $payload,
            [],
            [
                'file' => UploadedFile::fake()->image('slide.png')
            ],
            $headers,
            json_encode($payload)
        );

        $content = $response->getContent();
        $this->assertResponseStatus(201);
        $response = json_decode($content, true);

        $this->assertTrue(isset($response['public_url']));
    }

    private const LOCKED_DECK_PATH = 'upload/abc/deck.pptx';

    private const LOCKED_DECK_MESSAGE = 'File deck.pptx is protected (password or rights management) or not a valid .pptx file.';

    /**
     * Turns the upload integrity check on, puts a password-protected deck on the upload
     * disk as a chunked upload leaves it, and adds a media upload type that takes .pptx.
     */
    private function stageLockedDeck(): SummitMediaUploadType
    {
        Config::set('file_upload.integrity_check.mode', 'enforce');
        Config::set('file_upload.storage_driver', 'local');
        Storage::fake('local');
        Storage::disk('local')->put(self::LOCKED_DECK_PATH, file_get_contents(__DIR__ . '/Unit/Services/UploadIntegrity/fixtures/locked.pptx'));

        $media_file_type = new SummitMediaFileType();
        $media_file_type->setName("PPTX_".rand(1, 100));
        $media_file_type->setDescription("PPTX");
        $media_file_type->setAllowedExtensions("PPTX");
        self::$em->persist($media_file_type);

        $deck_type = new SummitMediaUploadType();
        $deck_type->setType($media_file_type);
        $deck_type->setName('DECK');
        $deck_type->setDescription("DECK");
        $deck_type->setMaxSize(2048);
        $deck_type->setMinUploadsQty(0);
        $deck_type->setMaxUploadsQty(4);
        $deck_type->setPrivateStorageType(\App\Models\Utils\IStorageTypesConstants::Local);
        $deck_type->setPublicStorageType(\App\Models\Utils\IStorageTypesConstants::Local);
        $deck_type->addPresentationType(self::$presentation->getType());
        self::$summit->addMediaUploadType($deck_type);
        self::$em->persist(self::$summit);
        self::$em->flush();

        return $deck_type;
    }

    public function testAddMediaUploadRejectsAPasswordProtectedDeck(){
        $deck_type = $this->stageLockedDeck();

        $params = [
            'id' => self::$summit->getId(),
            'presentation_id' => self::$presentation->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
        ];

        $payload = [
            'media_upload_type_id' => $deck_type->getId(),
            'filepath' => self::LOCKED_DECK_PATH,
        ];

        $response = $this->action
        (
            "POST",
            "OAuth2PresentationApiController@addPresentationMediaUpload",
            $params,
            $payload,
            [],
            [],
            $headers,
            json_encode($payload)
        );

        $this->assertResponseStatus(412);
        $this->assertSame([self::LOCKED_DECK_MESSAGE], json_decode($response->getContent(), true)['errors']);
    }

    public function testUpdateMediaUploadRejectsAPasswordProtectedDeck(){
        $deck_type = $this->stageLockedDeck();

        $media_upload = PresentationMediaUploadFactory::build([
            'media_upload_type' => $deck_type,
            'presentation' => self::$presentation,
            'file_name' => 'first.pptx',
        ]);
        self::$presentation->addMediaUpload($media_upload);
        self::$em->persist(self::$presentation);
        self::$em->flush();

        $params = [
            'id' => self::$summit->getId(),
            'presentation_id' => self::$presentation->getId(),
            'media_upload_id' => $media_upload->getId(),
        ];

        $headers = [
            "HTTP_Authorization" => " Bearer " . $this->access_token,
        ];

        $payload = [
            'filepath' => self::LOCKED_DECK_PATH,
        ];

        $response = $this->action
        (
            "PUT",
            "OAuth2PresentationApiController@updatePresentationMediaUpload",
            $params,
            $payload,
            [],
            [],
            $headers,
            json_encode($payload)
        );

        $this->assertResponseStatus(412);
        $this->assertSame([self::LOCKED_DECK_MESSAGE], json_decode($response->getContent(), true)['errors']);
    }
}
