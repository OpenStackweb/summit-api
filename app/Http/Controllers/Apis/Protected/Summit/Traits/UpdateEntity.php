<?php namespace App\Http\Controllers;
/**
 * Copyright 2020 OpenStack Foundation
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

use Libs\ModelSerializers\SerializerUtils;
use Illuminate\Support\Facades\Request;
use models\utils\IEntity;
use ModelSerializers\SerializerRegistry;

/**
 * Trait UpdateEntity
 * @package App\Http\Controllers
 */
trait UpdateEntity
{
    use BaseAPI;

    use RequestProcessor;

    use GetAndValidateJsonPayload;

    /**
     * @param array $payload
     * @return array
     */
    abstract function getUpdateValidationRules(array $payload): array;

    protected function updateEntitySerializerType()
    {
        return SerializerRegistry::SerializerType_Public;
    }

    /**
     * @param $id
     * @param array $payload
     * @return IEntity
     */
    abstract protected function updateEntity($id, array $payload): IEntity;

    /**
     * @param $id
     * @return mixed
     */
    public function update($id)
    {

        return $this->processRequest(function () use ($id) {

            $payload = $this->getJsonPayload($this->getUpdateValidationRules(Request::all()));

            $entity = $this->updateEntity($id, $payload);

            return $this->updated(SerializerRegistry::getInstance()
                ->getSerializer($entity, $this->updateEntitySerializerType())->serialize(
                    SerializerUtils::getExpand(),
                    SerializerUtils::getFields(),
                    SerializerUtils::getRelations()
                ));
        });

    }
}