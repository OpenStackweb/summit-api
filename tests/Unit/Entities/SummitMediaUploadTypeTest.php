<?php

namespace Tests\Unit\Entities;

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

use App\Models\Foundation\Summit\Factories\SummitMediaUploadTypeFactory;
use models\summit\SummitMediaUploadType;
use Tests\TestCase;

class SummitMediaUploadTypeTest extends TestCase
{
    public function testDescriptionIsOptional(): void
    {
        $type = SummitMediaUploadTypeFactory::build(['name' => 'Slides']);

        $this->assertNull($type->getDescription());
    }

    public function testCopyingATypeWithoutDescriptionKeepsItEmpty(): void
    {
        // SummitMediaUploadTypeService::cloneMediaUploadTypes copies the description this way
        $source = SummitMediaUploadTypeFactory::build(['name' => 'Slides']);
        $copy = new SummitMediaUploadType();
        $copy->setDescription($source->getDescription());

        $this->assertNull($copy->getDescription());
    }
}
