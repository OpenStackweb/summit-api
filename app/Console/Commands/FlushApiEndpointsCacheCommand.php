<?php namespace App\Console\Commands;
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
use Illuminate\Console\Command;

/**
 * Class FlushApiEndpointsCacheCommand
 * Invalidates the cached api endpoint lookups only, unlike cache:clear which flushes the whole Redis db.
 * @package App\Console\Commands
 */
final class FlushApiEndpointsCacheCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'api-endpoints:flush-cache';

    /**
     * @var string
     */
    protected $description = 'Invalidates the cached api endpoint lookups (run it after changing endpoints or scopes)';

    public function handle(): int
    {
        OAuth2BearerAccessTokenRequestValidator::flushEndpointCache();
        $this->info('api endpoint cache flushed');
        return self::SUCCESS;
    }
}
