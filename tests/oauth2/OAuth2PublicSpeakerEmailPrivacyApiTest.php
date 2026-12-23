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

use ModelSerializers\SerializerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Class OAuth2PublicSpeakerEmailPrivacyApiTest
 * @package Tests
 */
final class OAuth2PublicSpeakerEmailPrivacyApiTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;

    private $original_registry;

    protected function setUp(): void
    {
        parent::setUp();

        // SerializerRegistry is a process-wide singleton that keeps the request context of the
        // first application it was built in. Rebuild it for this test's application, as a real
        // request would, and hand the previous one back in tearDown.
        $prop = new \ReflectionProperty(SerializerRegistry::class, 'instance');
        $this->original_registry = $prop->getValue();
        $prop->setValue(null, null);

        self::$defaultMember = self::$member;
        self::$defaultMember2 = self::$member2;
        self::insertSummitTestData();
        self::$member->setPublicProfileShowEmail(true);
        self::$em->flush();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        (new \ReflectionProperty(SerializerRegistry::class, 'instance'))->setValue(null, $this->original_registry);
        parent::tearDown();
    }

    private function publicSummitUri(string $suffix): string
    {
        return sprintf('/api/public/v1/summits/%s/%s', self::$summit->getId(), $suffix);
    }

    private function findDefaultSpeaker(array $speakers): ?object
    {
        foreach ($speakers as $speaker) {
            if ($speaker->id == self::$defaultSpeaker->getId()) return $speaker;
        }
        return null;
    }

    public static function emailQueriesOnSpeakers(): array
    {
        return [
            'filter by email' => [['filter' => ['email==someone@example.com']]],
            'filter by submitter email' => [['filter' => ['presentations_submitter_email==someone@example.com']]],
            'order by email' => [['order' => '+email']],
        ];
    }

    public static function emailQueriesOnPublishedEvents(): array
    {
        return [
            'filter by speaker email' => [['filter' => ['speaker_email==someone@example.com']]],
            'filter by creator email' => [['filter' => ['created_by_email==someone@example.com']]],
            'order by creator email' => [['order' => '+created_by_email']],
        ];
    }

    #[DataProvider('emailQueriesOnSpeakers')]
    public function testAnonymousSpeakersListRejectsEmailQueries(array $query)
    {
        $this->call('GET', $this->publicSummitUri('speakers'), $query);

        $this->assertResponseStatus(412);
    }

    #[DataProvider('emailQueriesOnPublishedEvents')]
    public function testAnonymousPublishedEventsRejectEmailQueries(array $query)
    {
        $this->call('GET', $this->publicSummitUri('events/published'), $query);

        $this->assertResponseStatus(412);
    }

    public function testAnonymousSpeakersListReturnsBlankEmailWhenAccountToggleIsOn()
    {
        $response = $this->call('GET', $this->publicSummitUri('speakers'), ['per_page' => 100]);

        $this->assertResponseStatus(200);
        $speaker = $this->findDefaultSpeaker(json_decode($response->getContent())->data);
        $this->assertNotNull($speaker);
        $this->assertSame('', $speaker->email);
    }

    public function testAnonymousSpeakerReturnsBlankEmailWhenAccountToggleIsOn()
    {
        $response = $this->call('GET', $this->publicSummitUri('speakers/' . self::$defaultSpeaker->getId()));

        $this->assertResponseStatus(200);
        $this->assertSame('', json_decode($response->getContent())->email);
    }

    public function testAnonymousPublishedEventsReturnBlankEmailOnExpandedSpeakers()
    {
        $response = $this->call('GET', $this->publicSummitUri('events/published'), [
            'per_page' => 5,
            'expand' => 'speakers',
            'filter' => ['speaker_id==' . self::$defaultSpeaker->getId()],
        ]);

        $this->assertResponseStatus(200);
        $events = json_decode($response->getContent())->data;
        $this->assertNotEmpty($events);
        $speaker = $this->findDefaultSpeaker($events[0]->speakers);
        $this->assertNotNull($speaker);
        $this->assertSame('', $speaker->email);
    }
}
