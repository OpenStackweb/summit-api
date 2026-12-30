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

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\Events;
use LaravelDoctrine\ORM\Facades\Registry;
use models\utils\SilverstripeBaseModel;

/**
 * Makes the transaction service retry a unit of work: the first flush of the
 * outermost transaction fails with a deadlock, so the attempt is rolled back and
 * the closure runs again on a new entity manager, as it would in production.
 */
trait ForcesTransactionRetry
{
    private ?object $retry_trigger = null;

    /**
     * Fails one flush. Arm it right before the call under test, then check
     * assertTransactionWasRetried().
     *
     * @param int $skip_flushes outermost flushes to let through first, when the
     *        call under test runs other transactions before the one to retry
     */
    private function forceOneTransactionRetry(int $skip_flushes = 0): void
    {
        $this->forceTransactionRetryWhen(function () use (&$skip_flushes) {
            return $skip_flushes-- <= 0;
        });
    }

    /**
     * Fails the first flush of an outermost transaction for which $matches is true,
     * to pick the transaction to retry when the call under test runs several.
     *
     * @param \Closure $matches receives the entity manager being flushed
     */
    private function forceTransactionRetryWhen(\Closure $matches): void
    {
        $em = Registry::getManager(SilverstripeBaseModel::EntityManager);

        $this->retry_trigger = new class($em, $matches) {
            public bool $fired = false;

            public function __construct(private $em, private \Closure $matches)
            {
            }

            public function onFlush(): void
            {
                // level 1 is the flush of the outermost transaction
                if ($this->fired || $this->em->getConnection()->getTransactionNestingLevel() !== 1) return;
                if (!($this->matches)($this->em)) return;
                $this->fired = true;

                $deadlock = new class('Deadlock found when trying to get lock', '40001', 1213) extends AbstractException {
                };

                throw new DeadlockException($deadlock, null);
            }
        };

        $em->getEventManager()->addEventListener(Events::onFlush, $this->retry_trigger);
    }

    private function assertTransactionWasRetried(): void
    {
        $this->assertNotNull($this->retry_trigger, 'forceOneTransactionRetry() was not called');
        $this->assertTrue($this->retry_trigger->fired, 'no transaction flushed, so nothing was retried');
    }

    /**
     * Reads an entity as it is stored: entities loaded before the retry belong to
     * a discarded entity manager and keep what the failed attempt set in memory.
     */
    private function reloadFromDatabase(string $class, int $id): ?object
    {
        $em = Registry::getManager(SilverstripeBaseModel::EntityManager);
        $em->clear();

        return $em->find($class, $id);
    }
}
