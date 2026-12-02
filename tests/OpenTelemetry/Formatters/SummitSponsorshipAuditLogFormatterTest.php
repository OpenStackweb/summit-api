<?php

namespace Tests\OpenTelemetry\Formatters;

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

use App\Audit\ConcreteFormatters\SummitSponsorshipAuditLogFormatter;
use App\Audit\Interfaces\IAuditStrategy;
use models\main\Company;
use models\summit\Sponsor;
use models\summit\SponsorshipType;
use models\summit\SummitSponsorship;
use models\summit\SummitSponsorshipType;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\OpenTelemetry\Formatters\Support\AuditContextBuilder;
use Tests\TestCase;

class SummitSponsorshipAuditLogFormatterTest extends TestCase
{
    private const COMPANY_NAME = 'Acme Corp';
    private const TIER_NAME = 'Gold';
    private const TIER_ID = 2098;

    public static function eventProvider(): array
    {
        return [
            'creation' => [IAuditStrategy::EVENT_ENTITY_CREATION, [], 'created'],
            'update' => [IAuditStrategy::EVENT_ENTITY_UPDATE, ['custom_order' => [1, 2]], 'updated'],
            'deletion' => [IAuditStrategy::EVENT_ENTITY_DELETION, [], 'deleted'],
        ];
    }

    private function buildSponsorship(?SummitSponsorshipType $tier): SummitSponsorship
    {
        $company = new Company();
        $company->setName(self::COMPANY_NAME);

        $sponsor = new Sponsor();
        $sponsor->setCompany($company);

        $sponsorship = new SummitSponsorship();
        $sponsorship->setSponsor($sponsor);
        if (!is_null($tier)) {
            $sponsorship->setType($tier);
        }
        return $sponsorship;
    }

    private function buildTier(): SummitSponsorshipType
    {
        $type = new SponsorshipType();
        $type->setName(self::TIER_NAME);

        $tier = new SummitSponsorshipType();
        $tier->setType($type);
        // a tier referenced by a sponsorship is always persisted
        (new \ReflectionProperty(SummitSponsorshipType::class, 'id'))->setValue($tier, self::TIER_ID);
        return $tier;
    }

    private function format(string $event_type, SummitSponsorship $subject, array $change_set): ?string
    {
        $formatter = new SummitSponsorshipAuditLogFormatter($event_type);
        $formatter->setContext(AuditContextBuilder::default()->build());
        return $formatter->format($subject, $change_set);
    }

    /**
     * A tier deleted while sponsors still used it leaves SummitSponsorship.TypeID NULL
     * (ON DELETE SET NULL). Auditing those rows must not throw.
     */
    #[DataProvider('eventProvider')]
    public function testSponsorshipWithoutTierReportsUnknownType(string $event_type, array $change_set, string $verb): void
    {
        $result = $this->format($event_type, $this->buildSponsorship(null), $change_set);

        $this->assertNotNull($result);
        $this->assertStringContainsString($verb, $result);
        $this->assertStringContainsString("Type 'Unknown Type'", $result);
        $this->assertStringContainsString(sprintf("Sponsor '%s'", self::COMPANY_NAME), $result);
    }

    #[DataProvider('eventProvider')]
    public function testSponsorshipWithTierReportsTierAndSponsorNames(string $event_type, array $change_set, string $verb): void
    {
        $result = $this->format($event_type, $this->buildSponsorship($this->buildTier()), $change_set);

        $this->assertNotNull($result);
        $this->assertStringContainsString($verb, $result);
        $this->assertStringContainsString(sprintf("Type '%s'", self::TIER_NAME), $result);
        $this->assertStringContainsString(sprintf("Sponsor '%s'", self::COMPANY_NAME), $result);
    }

    public function testFormatterReturnsNullForInvalidSubject(): void
    {
        $formatter = new SummitSponsorshipAuditLogFormatter(IAuditStrategy::EVENT_ENTITY_CREATION);
        $formatter->setContext(AuditContextBuilder::default()->build());

        $this->assertNull($formatter->format(new \stdClass(), []));
    }
}
