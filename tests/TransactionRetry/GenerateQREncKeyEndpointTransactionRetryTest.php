<?php namespace Tests\TransactionRetry;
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

use Illuminate\Support\Facades\Queue;
use models\summit\Summit;
use Tests\InsertSummitTestData;
use Tests\ProtectedApiTestCase;

/**
 * Class GenerateQREncKeyEndpointTransactionRetryTest
 */
final class GenerateQREncKeyEndpointTransactionRetryTest extends ProtectedApiTestCase
{
    use InsertSummitTestData;
    use ForcesTransactionRetry;

    protected function setUp(): void
    {
        parent::setUp();
        self::$defaultMember = self::$member;
        self::insertSummitTestData();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    public function testEndpointReturnsTheStoredKeyWhenRetried(): void
    {
        Queue::fake();
        $summit_id = self::$summit->getId();

        // resolving the current user runs transactions of its own before the one under test
        $this->forceTransactionRetryWhen(fn($em) => !is_null($em->find(Summit::class, $summit_id)->getQRCodesEncKey()));

        $response = $this->action(
            "PUT",
            "OAuth2SummitApiController@generateQREncKey",
            ['id' => $summit_id],
            [],
            [],
            [],
            $this->getAuthHeaders()
        );

        $this->assertResponseStatus(201);
        $this->assertTransactionWasRetried();
        $this->assertSame(
            $this->reloadFromDatabase(Summit::class, $summit_id)->getQRCodesEncKey(),
            json_decode($response->getContent())->qr_codes_enc_key
        );
    }
}
