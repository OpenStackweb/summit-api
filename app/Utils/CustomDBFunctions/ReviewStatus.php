<?php namespace App\Utils\CustomDBFunctions;
/*
 * Copyright 2024 OpenStack Foundation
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
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;
/**
 * Class ReviewStatus
 * @package App\Utils\CustomDBFunctions
 */
class ReviewStatus extends FunctionNode
{
    public $activityId;

    /**
     * REVIEW_STATUS is a stored function created by hand on each server, so its return value
     * carries whatever collation the database default was at that time. Compared as is against
     * a bound value, a collation other than the connection one makes MySQL fail with error 1267
     * (Illegal mix of collations). CONVERT gives the result an implicit collation, which takes
     * precedence over the bound value, so the comparison works whatever the function returns.
     */
    public function getSql(SqlWalker $sqlWalker): string
    {
        return sprintf(
            'CONVERT(REVIEW_STATUS(%s) USING utf8mb4)',
            $sqlWalker->walkArithmeticExpression($this->activityId),
        );
    }

    /**
     * @inheritdoc
     */
    public function parse(Parser $parser):void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->activityId = $parser->ArithmeticExpression();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }
}