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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use LaravelDoctrine\ORM\Facades\Registry;
use models\utils\SilverstripeBaseModel;

/**
 * A second database session, standing for another request that runs at the same time as the
 * code under test.
 */
trait AnotherDatabaseSession
{
    private ?Connection $other_session = null;

    /** the hooks of beforeStoringA, removed with the session */
    private array $before_storing_hooks = [];

    private function openAnotherDatabaseSession(): void
    {
        $this->other_session = DriverManager::getConnection(
            Registry::getManager(SilverstripeBaseModel::EntityManager)->getConnection()->getParams()
        );
    }

    private function closeAnotherDatabaseSession(): void
    {
        $event_manager = Registry::getManager(SilverstripeBaseModel::EntityManager)->getEventManager();
        foreach ($this->before_storing_hooks as $hook) {
            $event_manager->removeEventListener(Events::prePersist, $hook);
        }
        $this->before_storing_hooks = [];

        if (is_null($this->other_session)) return;
        if ($this->other_session->isTransactionActive()) {
            $this->other_session->rollBack();
        }
        $this->other_session->close();
        $this->other_session = null;
    }

    /**
     * The other request takes a shared lock on one row and keeps it until its session is closed.
     */
    private function holdSharedLockOn(string $table, int $id): void
    {
        $this->other_session->beginTransaction();
        $this->other_session->executeQuery(sprintf('SELECT ID FROM %s WHERE ID = ? FOR SHARE', $table), [$id]);
    }

    /**
     * Whether the code under test holds a lock on the row: the other request asks for it without waiting.
     */
    private function isRowLocked(string $table, int $id): bool
    {
        $this->other_session->beginTransaction();
        try {
            $this->other_session->executeQuery(sprintf('SELECT ID FROM %s WHERE ID = ? FOR UPDATE NOWAIT', $table), [$id]);
            return false;
        } catch (DriverException $ex) {
            // 3572: the statement was aborted because the lock could not be acquired immediately
            if ($ex->getCode() !== 3572) throw $ex;
            return true;
        } finally {
            $this->other_session->rollBack();
        }
    }

    /**
     * Runs the callback once, when the code under test is about to store a new record of the given class:
     * after the lookup that did not find it.
     */
    private function beforeStoringA(string $entity_class, callable $callback): void
    {
        $hook = new class($entity_class, $callback) {
            private $entity_class;

            private $callback;

            public function __construct(string $entity_class, callable $callback)
            {
                $this->entity_class = $entity_class;
                $this->callback = $callback;
            }

            public function prePersist(PrePersistEventArgs $args): void
            {
                if (is_null($this->callback) || !$args->getObject() instanceof $this->entity_class) return;
                $callback = $this->callback;
                $this->callback = null;
                $callback();
            }
        };
        Registry::getManager(SilverstripeBaseModel::EntityManager)->getEventManager()
            ->addEventListener(Events::prePersist, $hook);
        $this->before_storing_hooks[] = $hook;
    }
}
