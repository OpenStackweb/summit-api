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

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Lists the transaction closures that may not survive a retry, by reading the source.
 *
 * Only the outermost closure of each lexical chain is inspected: what an inner one
 * captures was loaded inside the unit of work. A method that is only called from
 * inside another transaction is listed too, although it is safe.
 *
 * A finding has one or more of:
 *  - entity:       captures a variable known to hold an entity
 *  - unknown:      captures a variable whose type cannot be told from the source
 *  - by_ref:       writes to the outside through use (&$x), which a retry repeats
 *  - current_user: calls getCurrentUser(), which caches the Member across attempts
 */
final class TransactionClosureSurvey
{
    private const EntityNamespaces = ['models\\', 'App\\Models\\'];

    // services live in the model namespaces too, and they keep no state of the unit of work
    private const ServiceSuffix = '/(repository|service|strategy|factory|generator|api)$/i';

    private NodeFinder $finder;

    public function __construct()
    {
        $this->finder = new NodeFinder();
    }

    /**
     * @return array{closures: int, findings: array<int, array>}
     */
    public function run(string $directory): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $closures = 0;
        $findings = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') continue;

            $traverser = new NodeTraverser(new NameResolver(null, ['replaceNodes' => true]));
            $ast = $traverser->traverse($parser->parse(file_get_contents($file->getPathname())));

            foreach ($this->finder->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $method) {
                foreach ($this->outermostTransactions($method) as [$call, $scopes]) {
                    $closures++;
                    $finding = $this->inspect($call->args[0]->value, $scopes);
                    if (is_null($finding)) continue;

                    $findings[] = [
                        'file' => $file->getPathname(),
                        'line' => $call->args[0]->value->getStartLine(),
                        'method' => $method->name->toString(),
                    ] + $finding;
                }
            }
        }

        usort($findings, fn($a, $b) => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

        return ['closures' => $closures, 'findings' => $findings];
    }

    /**
     * @return array<int, array{0: Node\Expr\MethodCall, 1: Node\FunctionLike[]}> calls with the scopes around them
     */
    private function outermostTransactions(Node\FunctionLike $method): array
    {
        $found = [];
        $walk = function ($node, array $scopes) use (&$walk, &$found) {
            if ($this->isTransactionCall($node)) {
                $found[] = [$node, $scopes];
                return;
            }
            if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
                $scopes[] = $node;
            }
            foreach ($node->getSubNodeNames() as $name) {
                foreach (is_array($node->$name) ? $node->$name : [$node->$name] as $child) {
                    if ($child instanceof Node) $walk($child, $scopes);
                }
            }
        };
        $walk($method, [$method]);

        return $found;
    }

    private function isTransactionCall(Node $node): bool
    {
        return $node instanceof Node\Expr\MethodCall
            && $node->name instanceof Node\Identifier
            && $node->name->toString() === 'transaction'
            && isset($node->args[0])
            && ($node->args[0]->value instanceof Node\Expr\Closure || $node->args[0]->value instanceof Node\Expr\ArrowFunction);
    }

    private function inspect(Node\Expr $closure, array $scopes): ?array
    {
        $finding = ['entity' => [], 'unknown' => [], 'by_ref' => [], 'current_user' => false];

        foreach ($this->captured($closure) as $name => $byRef) {
            if ($byRef) $finding['by_ref'][] = $name;
            // the id of a discarded instance is still right
            $kind = !$byRef && $this->onlyReadsId($name, $closure) ? 'safe' : $this->kindOf($name, $scopes);
            if ($kind !== 'safe') $finding[$kind][] = $name;
        }

        $finding['current_user'] = !is_null($this->finder->findFirst($closure, fn(Node $n) =>
            $n instanceof Node\Expr\MethodCall
            && $n->name instanceof Node\Identifier
            && $n->name->toString() === 'getCurrentUser'
        ));

        return $finding['entity'] || $finding['unknown'] || $finding['by_ref'] || $finding['current_user']
            ? $finding : null;
    }

    private function onlyReadsId(string $name, Node\Expr $closure): bool
    {
        $isVariable = fn(Node $n) => $n instanceof Node\Expr\Variable && $n->name === $name;
        $body = $closure instanceof Node\Expr\Closure ? $closure->stmts : [$closure->expr];

        $uses = count($this->finder->find($body, $isVariable));
        $idReads = count($this->finder->find($body, fn(Node $n) =>
            $n instanceof Node\Expr\MethodCall
            && $isVariable($n->var)
            && $n->name instanceof Node\Identifier
            && $n->name->toString() === 'getId'
        ));

        return $uses > 0 && $uses === $idReads;
    }

    /**
     * @return array<string, bool> variable name => captured by reference
     */
    private function captured(Node\Expr $closure): array
    {
        $captured = [];
        if ($closure instanceof Node\Expr\Closure) {
            foreach ($closure->uses as $use) $captured[$use->var->name] = $use->byRef;
            return $captured;
        }

        $own = array_map(fn($p) => $p->var->name, $closure->params);
        foreach ($this->finder->findInstanceOf($closure->expr, Node\Expr\Variable::class) as $variable) {
            if ($variable->name !== 'this' && !in_array($variable->name, $own, true))
                $captured[$variable->name] = false;
        }

        return $captured;
    }

    /**
     * @return string entity, unknown or safe
     */
    private function kindOf(string $name, array $scopes): string
    {
        // innermost scope first
        foreach (array_reverse($scopes) as $scope) {
            foreach ($scope->getParams() as $param) {
                if ($param->var->name !== $name) continue;
                if (!is_null($param->type)) return $this->kindOfType($param->type);
                return $this->kindByName($name);
            }

            $assigned = $this->finder->findFirst($scope->getStmts() ?? [], fn(Node $n) =>
                $n instanceof Node\Expr\Assign && $n->var instanceof Node\Expr\Variable && $n->var->name === $name
            );
            if (!is_null($assigned)) return $this->kindOfExpression($assigned->expr, $name);
        }

        return $this->kindByName($name);
    }

    private function kindOfType(Node $type): string
    {
        if ($type instanceof Node\NullableType) return $this->kindOfType($type->type);
        if ($type instanceof Node\UnionType) {
            $kinds = array_map(fn($t) => $this->kindOfType($t), $type->types);
            return in_array('entity', $kinds, true) ? 'entity' : 'safe';
        }
        if ($type instanceof Node\Name && !preg_match(self::ServiceSuffix, $type->toString())) {
            foreach (self::EntityNamespaces as $namespace) {
                if (str_starts_with($type->toString(), $namespace)) return 'entity';
            }
        }

        return 'safe';
    }

    private function kindByName(string $name): string
    {
        return preg_match('/(^|_)(id|ids|payload|data|email|slug|hash)$/i', $name)
            || preg_match(self::ServiceSuffix, $name) ? 'safe' : 'unknown';
    }

    private function kindOfExpression(Node\Expr $expr, string $name): string
    {
        if ($expr instanceof Node\Scalar || $expr instanceof Node\Expr\Array_ || $expr instanceof Node\Expr\ConstFetch
            || $expr instanceof Node\Expr\Cast || $expr instanceof Node\Expr\BinaryOp) return 'safe';

        if ($expr instanceof Node\Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            $method = $expr->name->toString();
            if ($method === 'getCurrentUser') return 'entity';
            if (preg_match('/^(getById|getBy|find)/', $method)) return 'entity';
            if (preg_match('/(Id|Ids)$/', $method)) return 'safe';
        }

        return $this->kindByName($name);
    }
}
