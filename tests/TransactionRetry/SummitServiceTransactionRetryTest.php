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

use App\Jobs\EncryptAllSummitBadgeQRCodes;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Queue;
use models\summit\Summit;
use services\model\ISummitService;
use Tests\BrowserKitTestCase;
use Tests\InsertSummitTestData;

/**
 * Class SummitServiceTransactionRetryTest
 */
final class SummitServiceTransactionRetryTest extends BrowserKitTestCase
{
    use InsertSummitTestData;
    use ForcesTransactionRetry;

    protected function setUp(): void
    {
        parent::setUp();
        self::insertSummitTestData();
    }

    protected function tearDown(): void
    {
        self::clearSummitTestData();
        parent::tearDown();
    }

    public function testGenerateQREncKeyStoresTheReturnedKeyWhenRetried(): void
    {
        Queue::fake();
        $summit_id = self::$summit->getId();
        $this->assertNull(self::$summit->getQRCodesEncKey());

        $this->forceOneTransactionRetry();
        $key = App::make(ISummitService::class)->generateQREncKey(self::$summit);

        $this->assertTransactionWasRetried();
        $this->assertSame($key, $this->reloadFromDatabase(Summit::class, $summit_id)->getQRCodesEncKey());
        Queue::assertPushed(EncryptAllSummitBadgeQRCodes::class, 1);
    }
}
