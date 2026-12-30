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

use App\Jobs\MemberAssocSummitOrders;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Bus;
use LaravelDoctrine\ORM\Facades\Registry;
use libs\utils\ITransactionService;
use models\main\Member;
use models\oauth2\IResourceServerContext;
use models\utils\SilverstripeBaseModel;
use Tests\BrowserKitTestCase;

/**
 * Class ResourceServerContextTransactionRetryTest
 */
final class ResourceServerContextTransactionRetryTest extends BrowserKitTestCase
{
    use ForcesTransactionRetry;

    private string $external_id;

    private string $email;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->external_id = (string)mt_rand(100000000, 999999999);
        $this->email = sprintf('ctx-retry-%s@test.com', uniqid());
    }

    public function testFirstResolutionStoresTheClaimsWhenRetried(): void
    {
        $member_id = $this->persistMember();
        $ctx = $this->contextFor('NewFirst');

        // the lookup by external id is a transaction of its own
        $this->forceOneTransactionRetry(1);
        $member = $ctx->getCurrentUser(false);

        $this->assertTransactionWasRetried();
        $this->assertSame($member, $ctx->getCurrentUser(false));
        $this->assertSame('NewFirst', $this->storedMember($member_id)->getFirstName());
        Bus::assertDispatchedTimes(MemberAssocSummitOrders::class, 1);
    }

    public function testDeferredFieldSyncStoresTheClaimsWhenRetried(): void
    {
        $member_id = $this->persistMember();
        $ctx = $this->contextFor('NewFirst');
        $ctx->getCurrentUser(false, false);

        $this->forceOneTransactionRetry();
        $ctx->getCurrentUser(false, true);

        $this->assertTransactionWasRetried();
        $this->assertSame('NewFirst', $this->storedMember($member_id)->getFirstName());
    }

    public function testDeferredGroupSyncStoresTheGroupWhenRetried(): void
    {
        $member_id = $this->persistMember();
        $slug = sprintf('idp-group-%s', uniqid());
        $ctx = $this->contextFor('OldFirst', [['slug' => $slug]]);
        $ctx->getCurrentUser(false);

        $this->forceOneTransactionRetry();
        $ctx->getCurrentUser(true);

        $this->assertTransactionWasRetried();
        $this->assertTrue($this->storedMember($member_id)->belongsToGroup($slug));
    }

    /**
     * The Member is cached for the whole request, a later unit of work must get
     * one that its entity manager knows.
     */
    public function testChangesToTheCurrentUserAreStoredWhenAnotherTransactionIsRetried(): void
    {
        $member_id = $this->persistMember();
        $ctx = $this->contextFor('OldFirst');
        $ctx->getCurrentUser(false);

        $this->forceOneTransactionRetry();
        App::make(ITransactionService::class)->transaction(function () use ($ctx) {
            $ctx->getCurrentUser(false)->setBio('stored after the retry');
        });

        $this->assertTransactionWasRetried();
        $this->assertSame('stored after the retry', $this->storedMember($member_id)->getBio());
    }

    public function testUserCreatedByARolledBackAttemptIsCreatedAgain(): void
    {
        $ctx = $this->contextFor('NewFirst');

        $this->forceOneTransactionRetry();
        $member_id = App::make(ITransactionService::class)->transaction(function () use ($ctx) {
            $member = $ctx->getCurrentUser(false);
            $member->setBio('stored after the retry');
            return $member->getId();
        });

        $this->assertTransactionWasRetried();
        $this->assertSame('stored after the retry', $this->storedMember($member_id)?->getBio());
    }

    private function contextFor(string $first_name, array $groups = []): IResourceServerContext
    {
        $ctx = App::make(IResourceServerContext::class);
        $ctx->setAuthorizationContext([
            'user_id'             => $this->external_id,
            'external_user_id'    => $this->external_id,
            'user_identifier'     => 'test',
            'user_email'          => $this->email,
            'user_email_verified' => true,
            'user_first_name'     => $first_name,
            'user_last_name'      => 'Last',
            'user_groups'         => $groups,
        ]);

        return $ctx;
    }

    private function persistMember(): int
    {
        $em = Registry::getManager(SilverstripeBaseModel::EntityManager);
        $member = new Member();
        $member->setEmail($this->email);
        $member->setActive(true);
        $member->setFirstName('OldFirst');
        $member->setLastName('Last');
        $member->setEmailVerified(true);
        $member->setUserExternalId(intval($this->external_id));
        $em->persist($member);
        $em->flush();

        return $member->getId();
    }

    private function storedMember(int $member_id): ?Member
    {
        return $this->reloadFromDatabase(Member::class, $member_id);
    }
}
