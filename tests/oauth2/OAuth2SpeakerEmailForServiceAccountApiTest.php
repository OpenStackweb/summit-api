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

use App\Models\ResourceServer\IAccessTokenService;
use App\Security\SummitScopes;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use models\oauth2\AccessToken;
use ModelSerializers\SerializerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Class OAuth2SpeakerEmailForServiceAccountApiTest
 * @package Tests
 */
final class OAuth2SpeakerEmailForServiceAccountApiTest extends ProtectedApiTestCase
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
        self::$presentations[0]->setCreatedBy(self::$member);
        self::$em->flush();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        (new \ReflectionProperty(SerializerRegistry::class, 'instance'))->setValue(null, $this->original_registry);
        parent::tearDown();
    }

    /**
     * client credentials: a token with no user behind it
     * @param array $extra_scopes
     */
    private function actAsServiceAccount(array $extra_scopes): void
    {
        $scopes = array_merge([SummitScopes::ReadSummitData, SummitScopes::ReadAllSummitData], $extra_scopes);
        App::singleton(IAccessTokenService::class, function () use ($scopes) {
            return new class($scopes) implements IAccessTokenService {
                public function __construct(private array $scopes) {}

                public function get($token_value)
                {
                    $url = Config::get('app.scope_base_realm');
                    return AccessToken::createFromParams([
                        'access_token'        => '123456789',
                        'scope'               => implode(' ', $this->scopes),
                        'client_id'           => '1',
                        'audience'            => parse_url($url)['host'],
                        'user_id'             => null,
                        'user_external_id'    => null,
                        'expires_in'          => 3600,
                        'application_type'    => 'SERVICE',
                        'allowed_return_uris' => '',
                        'allowed_origins'     => '',
                        'user_groups'         => [[]],
                    ]);
                }
            };
        });
    }

    private function summitUri(string $suffix): string
    {
        return sprintf('/api/v1/summits/%s/%s', self::$summit->getId(), $suffix);
    }

    public static function emailQueries(): array
    {
        return [
            'speakers: filter by email' => ['speakers', ['filter' => ['email==someone@example.com']]],
            'speakers: filter by submitter email' => ['speakers', ['filter' => ['presentations_submitter_email==someone@example.com']]],
            'speakers: order by email' => ['speakers', ['order' => '+email']],
            'published events: filter by speaker email' => ['events/published', ['filter' => ['speaker_email==someone@example.com']]],
            'published events: filter by creator email' => ['events/published', ['filter' => ['created_by_email==someone@example.com']]],
            'published events: order by creator email' => ['events/published', ['order' => '+created_by_email']],
            'presentations: filter by speaker email' => ['presentations', ['filter' => ['speaker_email==someone@example.com']]],
            'presentations: filter by creator email' => ['presentations', ['filter' => ['created_by_email==someone@example.com']]],
            'presentations: order by creator email' => ['presentations', ['order' => '+created_by_email']],
            'voteable presentations: filter by speaker email' => ['presentations/voteable', ['filter' => ['speaker_email==someone@example.com']]],
            'voteable presentations: filter by creator email' => ['presentations/voteable', ['filter' => ['created_by_email==someone@example.com']]],
            'voteable presentations: order by creator email' => ['presentations/voteable', ['order' => '+created_by_email']],
            'unpublished events: filter by speaker email' => ['events/unpublished', ['filter' => ['speaker_email==someone@example.com']]],
            'unpublished events: filter by creator email' => ['events/unpublished', ['filter' => ['created_by_email==someone@example.com']]],
        ];
    }

    #[DataProvider('emailQueries')]
    public function testServiceAccountWithoutEmailScopeCannotQueryByEmail(string $suffix, array $query)
    {
        $this->actAsServiceAccount([]);

        $this->call('GET', $this->summitUri($suffix), $query, [], [], $this->getAuthHeaders());

        $this->assertResponseStatus(412);
    }

    public function testServiceAccountWithEmailScopeStillQueriesByEmail()
    {
        $this->actAsServiceAccount([SummitScopes::ReadSpeakersDataEmail]);
        $email = self::$member->getEmail();

        $response = $this->call('GET', $this->summitUri('speakers'), [
            'filter' => ['email==' . $email, 'presentations_submitter_email==' . $email],
            'order' => '+email',
        ], [], [], $this->getAuthHeaders());

        $this->assertResponseStatus(200);
        $speakers = json_decode($response->getContent())->data;
        $this->assertCount(1, $speakers);
        $this->assertEquals(self::$defaultSpeaker->getId(), $speakers[0]->id);

        $response = $this->call('GET', $this->summitUri('events/published'), [
            'filter' => ['speaker_email==' . $email, 'created_by_email==' . $email],
            'order' => '+created_by_email',
        ], [], [], $this->getAuthHeaders());

        $this->assertResponseStatus(200);
        $this->assertEquals(1, json_decode($response->getContent())->total);

        $response = $this->call('GET', $this->summitUri('presentations'), [
            'filter' => ['speaker_email==' . $email, 'created_by_email==' . $email],
            'order' => '+created_by_email',
        ], [], [], $this->getAuthHeaders());

        $this->assertResponseStatus(200);
        $this->assertEquals(1, json_decode($response->getContent())->total);
    }
}
