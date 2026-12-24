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

use App\Http\Middleware\OAuth2BearerAccessTokenRequestValidator;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Class ApiEndpointsCacheFlushTest
 */
class ApiEndpointsCacheFlushTest extends TestCase
{
    private const Key = OAuth2BearerAccessTokenRequestValidator::EndpointCacheVersionKey;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('cache.default', 'array');
        Cache::forever(self::Key, 'previous');
    }

    private function finish(string $command, int $exit_code): void
    {
        Event::dispatch(new CommandFinished($command, new ArrayInput([]), new NullOutput(), $exit_code));
    }

    public function testFlushCommandRotatesTheVersionOnly(): void
    {
        Cache::forever('unrelated_key', 'kept');

        $this->assertSame(0, Artisan::call('api-endpoints:flush-cache'));

        $this->assertNotSame('previous', Cache::get(self::Key));
        $this->assertSame('kept', Cache::get('unrelated_key'));
    }

    public function testMigrationCommandsRotateTheVersionEvenWhenTheyFail(): void
    {
        foreach (['migrate', 'execute', 'rollback'] as $name) {
            Cache::forever(self::Key, 'previous');
            $this->finish('doctrine:migrations:' . $name, 1);
            $this->assertNotSame('previous', Cache::get(self::Key), $name);
        }
    }

    public function testOtherCommandsKeepTheVersion(): void
    {
        $this->finish('doctrine:migrations:status', 0);

        $this->assertSame('previous', Cache::get(self::Key));
    }
}
