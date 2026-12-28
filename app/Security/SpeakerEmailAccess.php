<?php
namespace App\Security;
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

use models\oauth2\IResourceServerContext;

/**
 * Who may see a speaker's email, or confirm it through a filter or an order.
 * Class SpeakerEmailAccess
 * @package App\Security
 */
final class SpeakerEmailAccess
{
    /**
     * A service account (a token with no user) sees speaker email only with the email scope.
     * @param IResourceServerContext $ctx
     * @return bool
     */
    public static function isServiceWithEmailScope(IResourceServerContext $ctx): bool
    {
        return $ctx->getApplicationType() === IResourceServerContext::ApplicationType_Service
            && in_array(SummitScopes::ReadSpeakersDataEmail, $ctx->getCurrentScope());
    }

    /**
     * A token that carries a user, or a service account with the email scope. Reads the user id
     * from the token, so it does not trigger the member sync of getCurrentUser().
     * @param IResourceServerContext $ctx
     * @return bool
     */
    public static function canQueryByEmail(IResourceServerContext $ctx): bool
    {
        return !is_null($ctx->getCurrentUserId()) || self::isServiceWithEmailScope($ctx);
    }
}
