<?php namespace App\Http\Middleware;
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

use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Response;

/**
 * Answers 404 on the public member directory routes unless members.public_directory_enabled is on.
 * Checked per request, so a cached route table cannot keep a stale value.
 * Class PublicMemberDirectoryMiddleware
 * @package App\Http\Middleware
 */
final class PublicMemberDirectoryMiddleware
{
    public function handle($request, Closure $next)
    {
        if (!Config::get('members.public_directory_enabled', false)) {
            return Response::json(['message' => 'Entity Not Found'], 404);
        }
        return $next($request);
    }
}
