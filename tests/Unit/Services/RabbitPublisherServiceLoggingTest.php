<?php namespace Tests\Unit\Services;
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

use App\Services\Utils\RabbitPublisherService;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Class RabbitPublisherServiceLoggingTest
 *
 * Production runs summit-api at DEBUG level, and RabbitPublisherService::publish() opens a new
 * connection on every attempt, so its connect line is written for every message published, and
 * a failed attempt is logged at ERROR. The test publishes with a marked password to a closed
 * local port and asserts that the password is in no log line, while the broker coordinates and
 * the reason the connection failed still are.
 *
 * No Laravel app is booted: a bare container provides the Log and Config facades and the logger
 * records every line. publish() retries a failed connection forever, so the logger stops it by
 * throwing once it has recorded the first ERROR line.
 *
 * @package Tests\Unit\Services
 */
class RabbitPublisherServiceLoggingTest extends TestCase
{
    private const Password = 'rabbitmq_leakcheck_password';

    private object $logger;

    /**
     * ini values restored in tearDown(); see setUp().
     */
    private array $ini = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Production keeps call arguments in exception traces (zend.exception_ignore_args off),
        // so logging an exception object writes the first bytes of every string argument.
        // Keep the arguments and lift the length cap, so a leak shows the whole marked value.
        foreach (['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '1000000'] as $name => $value) {
            $this->ini[$name] = ini_get($name);
            ini_set($name, $value);
        }
        Facade::clearResolvedInstances();
        $app = new Container();
        $this->logger = new class extends AbstractLogger {
            public array $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = $level . ' ' . (string)$message . ' ' . json_encode($context);
                if ($level === 'error') {
                    throw new StopPublishRetries();
                }
            }
        };
        $app->instance('log', $this->logger);
        $app->instance('config', new Repository([]));
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        foreach ($this->ini as $name => $value) {
            ini_set($name, (string)$value);
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    private function linesWith(string $needle): array
    {
        return array_values(array_filter($this->logger->lines, fn (string $line) => str_contains($line, $needle)));
    }

    public function testPublishDoesNotLogThePasswordWhenTheConnectionFails(): void
    {
        $service = new RabbitPublisherService(
            'leakcheck-exchange',
            '127.0.0.1',
            1,
            'leakcheck_login',
            self::Password,
            'leakcheck_vhost'
        );

        $stopped = false;
        try {
            $service->publish(['id' => 1]);
        } catch (StopPublishRetries $ex) {
            $stopped = true;
        }

        $this->assertTrue($stopped, 'nothing listens on the closed port, so the first attempt must fail and be logged');
        foreach ($this->logger->lines as $line) {
            $this->assertStringNotContainsString(self::Password, $line, 'the RabbitMQ password was written to the log');
        }
        $connect_lines = $this->linesWith('RabbitPublisherService::connect');
        $this->assertCount(1, $connect_lines, 'connect() must still log the connection it opens');
        foreach (['127.0.0.1', 'leakcheck_login', 'leakcheck_vhost'] as $coordinate) {
            $this->assertStringContainsString($coordinate, $connect_lines[0]);
        }
        $error_lines = $this->linesWith('error ');
        $this->assertCount(1, $error_lines);
        $this->assertStringContainsString('127.0.0.1:1', $error_lines[0], 'the error line must still say which connection failed');
    }
}

/**
 * Thrown by the test logger to end publish()'s retry loop, which catches Exception only.
 */
final class StopPublishRetries extends \Error
{
}
