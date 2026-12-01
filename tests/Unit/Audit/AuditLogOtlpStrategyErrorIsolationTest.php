<?php namespace Tests\Unit\Audit;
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

use App\Audit\AuditContext;
use App\Audit\AuditLogOtlpStrategy;
use App\Audit\IAuditLogFormatter;
use App\Audit\IAuditLogFormatterFactory;
use App\Audit\Interfaces\IAuditStrategy;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * AuditEventListener audits every scheduled entity of a flush in turn, so a formatter
 * failure on one entity must stay inside AuditLogOtlpStrategy::audit and not skip the rest.
 */
class AuditLogOtlpStrategyErrorIsolationTest extends TestCase
{
    public function testFormatterErrorIsLoggedAndNotRethrown(): void
    {
        config(['opentelemetry.enabled' => true]);

        $formatter = new class implements IAuditLogFormatter {
            public function setContext(AuditContext $ctx): void {}

            public function format($subject, array $change_set): ?string
            {
                throw new \TypeError('Return value must be of type SummitSponsorshipType, null returned');
            }
        };

        $factory = $this->createMock(IAuditLogFormatterFactory::class);
        $factory->method('isAuditDisabled')->willReturn(false);
        $factory->method('make')->willReturn($formatter);

        Log::spy();

        (new AuditLogOtlpStrategy($factory))->audit(
            new \stdClass(),
            [],
            IAuditStrategy::EVENT_ENTITY_DELETION,
            new AuditContext()
        );

        Log::shouldHaveReceived('error')
            ->once()
            ->with(\Mockery::on(fn(string $message) => str_contains($message, 'null returned')), \Mockery::type('array'));
    }
}
