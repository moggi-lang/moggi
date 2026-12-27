<?php declare(strict_types=1);

namespace Moggi\Syntax\Ast;

use function Moggi\Semantics\Kernel\boolFalseCtor;
use function Moggi\Semantics\Kernel\boolTrueCtor;
use function Moggi\Syntax\isConstructorOperator;

require_once __DIR__ . '/ast_types.php';
require_once __DIR__ . '/names.php';

/**
 * Deep-copy an AST subtree.
 *
 * Parsed declaration nodes are shared: a class default body is re-checked once
 * per instance site, and type checking rewrites bodies in place (evidence
 * resolution, intrinsic rewriting, type zonking). Every reuse must start from
 * a fresh copy, or the first instance's elaborated body leaks into the next.
 */
function copyNode(AstNode $node): AstNode
{
    return \unserialize(\serialize($node));
}

/**
 * A desugared `@@\x -> …` parameter carrying the position of the pattern the user wrote.
 *
 * The parameter is synthetic, but it stands for a real piece of source: reporting it at line 0
 * leaves a diagnostic about a `do` or list-comprehension pattern with nowhere to point.
 */
function lambdaParamFor(AstNode $pattern): LambdaParam
{
    return new LambdaParam(
        $pattern,
        null,
        $pattern->line,
        $pattern->col,
        $pattern->endCol,
    );
}

/**
 * A lambda as a function of variables.
 *
 * A pattern lambda `\p1 … pn -> e` desugars to
 * `\x1 … xn -> case x1 of p1 -> … case xn of pn -> e`, and the IR binds a
 * lambda's parameters as slots, so the source form is turned into that one
 * here, in the sugar stage: every later pass sees only variable parameters.
 * A variable or wildcard parameter is already in that form and keeps its own
 * name, so an ordinary lambda comes back unchanged.
 *
 * A pattern the checker cannot prove total is a match failure at run time, as
 * it is for a function clause, so the generated `case` opts out of the
 * exhaustiveness requirement a written `case` carries. A binding form that has
 * an answer for a pattern it does not match -- a `do` statement's `fail`, a list
 * comprehension's dropped element -- passes it as `$onFail`, which becomes the
 * case's last alternative.
 *
 * @param array<int, \Moggi\Syntax\Ast\LambdaParam|\Moggi\Syntax\Ast\AstNode> $params
 */
function desugarLambdaPatterns(array $params, AstNode $body, ?AstNode $onFail = null): Lambda
{
    static $fresh = 0;

    
    $binders = [];
    foreach ($params as $param) {
        $pattern = $param instanceof LambdaParam ? $param->pattern : $param;
        $type = $param instanceof LambdaParam ? $param->type : null;
        if ($pattern instanceof PatVar || $pattern instanceof PatWild) {
            $binders[] = [$param instanceof LambdaParam ? $param : lambdaParamFor($pattern), null];

            continue;
        }

        $name = '__lam' . $fresh++;
        $binders[] = [
            new LambdaParam(new PatVar($name), $type, $pattern->line, $pattern->col, $pattern->endCol),
            $pattern,
        ];
    }

    $result = $body;
    for ($i = \count($binders) - 1; $i >= 0; --$i) {
        [$param, $pattern] = $binders[$i];
        if ($pattern === null) {
            continue;
        }
        $alts = [new Alt($pattern, $result)];
        if ($onFail !== null) {
            $alts[] = new Alt(new PatWild($pattern->line, $pattern->col, $pattern->endCol), $onFail);
        }
        $case = new CaseExpr(
            new Variable($param->pattern->name),
            $alts,
            $pattern->line,
            $pattern->col,
            $pattern->endCol,
        );
        $case->exhaustiveCheck = false;
        $result = $case;
    }

    $first = $binders[0][0] ?? null;

    return new Lambda(
        \array_column($binders, 0),
        $result,
        $first->line ?? 0,
        $first->col ?? 0,
        $first->endCol ?? 0,
    );
}

function desugarEnumFrom(AstNode $from): AstNode
{
    $node = new Apply(new Variable('enumFrom'), $from);
    $node->enumForm = ['kind' => 'from', 'from' => $from];

    return $node;
}

function desugarEnumFromThen(AstNode $from, AstNode $then): AstNode
{
    $node = new Apply(new Apply(new Variable('enumFromThen'), $from), $then);
    $node->enumForm = ['kind' => 'then', 'from' => $from, 'then' => $then];

    return $node;
}

function desugarEnumFromTo(AstNode $from, AstNode $to): AstNode
{
    $node = new Apply(new Apply(new Variable('enumFromTo'), $from), $to);
    $node->enumForm = ['kind' => 'to', 'from' => $from, 'to' => $to];

    return $node;
}

function desugarEnumFromThenTo(AstNode $from, AstNode $then, AstNode $to): AstNode
{
    $node = new Apply(
        new Apply(new Apply(new Variable('enumFromThenTo'), $from), $then),
        $to,
    );
    $node->enumForm = ['kind' => 'then-to', 'from' => $from, 'then' => $then, 'to' => $to];

    return $node;
}

/**
 * A list comprehension, in the `concatMap`/`case` shape the checker and backends consume.
 *
 * The qualifiers are recorded on the result so the formatter can print the comprehension the
 * author wrote; without them `[x | x <- xs]` would come back as `concatMap (\x -> [x]) xs`.
 *
 * @param list<QualGen|QualGuard|QualLet> $qualifiers
 */
function desugarListComp(AstNode $expr, array $qualifiers): AstNode
{
    $node = desugarListCompShape($expr, $qualifiers);
    if ($qualifiers !== []) {
        $node->setListComp(['expr' => $expr, 'qualifiers' => \array_values($qualifiers)]);
    }

    return $node;
}

/**
 * The desugaring itself; {@see desugarListComp()} records the sugar on what this returns.
 *
 * @param list<QualGen|QualGuard|QualLet> $qualifiers
 */
function desugarListCompShape(AstNode $expr, array $qualifiers): AstNode
{
    if ($qualifiers === []) {
        return new ListLit([$expr]);
    }

    $qual = $qualifiers[0];
    $rest = \array_slice($qualifiers, 1);

    if ($qual instanceof QualGen) {
        $inner = desugarListCompShape($expr, $rest);

        return new Apply(
            new Apply(
                new Variable('concatMap'),
                desugarLambdaPatterns([$qual->pattern], $inner, new ListLit([])),
            ),
            $qual->expr,
        );
    }

    $inner = desugarListCompShape($expr, $rest);

    if ($qual instanceof QualLet) {
        return new LetExpr($qual->bindings, $inner);
    }

    if (! $qual instanceof QualGuard) {
        throw new \InvalidArgumentException('list comprehension qualifier must be a guard');
    }

    return new CaseExpr($qual->expr, [
        new Alt(new PatCon(boolTrueCtor(), []), $inner),
        new Alt(new PatCon(boolFalseCtor(), []), new ListLit([])),
    ]);
}

/**
 * @param list<AstNode> $stmts `do` statements, as parsed
 * @param string $bind the method the block sequences with, read off the declaration that implies the
 *   bind role ({@see \Moggi\Semantics\Kernel}) — the desugaring names no operator itself
 * @param ?string $fail the method a pattern that does not match runs, read off the class that
 *   declares the fail role; a bind whose pattern is a variable never needs it
 */
/**
 * A pattern whose match cannot fail: variables, wildcards, and tuple patterns
 * made only of irrefutable subpatterns. Such a `do` bind never calls `fail`.
 */
function patternIsIrrefutable(AstNode $pattern): bool
{
    if ($pattern instanceof PatVar || $pattern instanceof PatWild) {
        return true;
    }
    if ($pattern instanceof PatTuple) {
        foreach ($pattern->elements as $element) {
            if (! patternIsIrrefutable($element)) {
                return false;
            }
        }

        return true;
    }

    return false;
}

function desugarDo(array $stmts, string $bind, ?string $fail = null): AstNode
{
    if ($stmts === []) {
        throw new \InvalidArgumentException('empty do block');
    }

    $first = $stmts[0];
    $rest = \array_slice($stmts, 1);

    return match ($first::class) {
        DoBind::class => (function () use ($first, $rest, $bind, $fail): AstNode {
            $inner = desugarDo($rest, $bind, $fail);
            $pattern = $first->pattern;
            if ($pattern instanceof PatWild) {
                $pattern = new PatVar('__doWild');
            }

            $onFail = patternIsIrrefutable($pattern) || $fail === null
                ? null
                : new Apply(
                    new Variable($fail),
                    new StringLit('Pattern match failure in `do` expression', $pattern->line ?? 0, $pattern->col ?? 0, $pattern->endCol ?? 0),
                );

            return new Infix($bind, $first->expr, desugarLambdaPatterns([$pattern], $inner, $onFail));
        })(),
        DoLet::class => (function () use ($first, $rest, $bind, $fail): AstNode {
            $inner = desugarDo($rest, $bind, $fail);

            return new LetExpr(
                \array_map(
                    static fn (DoBind $bind): Binding => new Binding(
                        $bind->pattern,
                        $bind->expr,
                        $bind->line,
                        $bind->col,
                        $bind->endCol,
                    ),
                    $first->bindings,
                ),
                $inner,
            );
        })(),
        DoExprStmt::class => $rest === []
            ? $first->expr
            : new Infix($bind, $first->expr, new Lambda([new LambdaParam(new PatVar('__doUnit'))], desugarDo($rest, $bind, $fail))),
        default => throw new \InvalidArgumentException('invalid do statement'),
    };
}

function moduleName(array $path): string
{
    return \implode('.', $path);
}

function dump(AstNode $node, int $indent = 0): string
{
    $pad = \str_repeat('  ', $indent);

    return match ($node::class) {
        Program::class => $pad . "program\n"
            . ($node->moduleBackend !== null ? $pad . '  module_backend ' . $node->moduleBackend . "\n" : '')
            . ($node->backendMap !== []
                ? $pad . "  backend_map\n" . \implode('', \array_map(
                    static fn (string $backend, string $module): string => $pad . '    '
                        . $backend . ': ' . $module . "\n",
                    \array_keys($node->backendMap),
                    \array_values($node->backendMap),
                ))
                : '')
            . \implode('', \array_map(
                static fn (AstNode $item): string => dump($item, $indent + 1),
                $node->items,
            )),
        ForeignTypeDecl::class => $pad . 'foreign_type ' . $node->backend . ' '
            . $node->name . ' ' . \json_encode($node->hostType) . "\n",
        ForeignImportDecl::class => $pad . 'foreign_import ' . $node->backend . ' ' . $node->kind . ' '
            . $node->name . ' ' . \json_encode($node->path) . ' :: '
            . dumpTypeInline($node->type) . "\n",
        SignatureOnly::class => $pad . "signature_only\n",
        DataDecl::class => $pad . ($node->isNewtype ? 'newtype ' : 'data ') . $node->name
            . (\count($node->params) > 0 ? ' ' . \implode(' ', \array_map(
                static fn (DataParam $param): string => dumpDataParam($param),
                $node->params,
            )) : '') . "\n"
            . \implode('', \array_map(
                static fn (ConstructorDecl $ctor): string => dump($ctor, $indent + 1),
                $node->constructors,
            ))
            . ($node->derivingClasses !== []
                ? $pad . '  deriving (' . \implode(', ', \array_map(
                    static function (DerivingClassRef $c): string {
                        $prefix = match ($c->strategy) {
                            'stock' => 'stock ',
                            'newtype' => 'newtype ',
                            'anyclass' => 'anyclass ',
                            'via' => $c->viaType !== null
                                ? 'via (' . dumpTypeInline($c->viaType) . ') '
                                : 'via ',
                            default => '',
                        };

                        return $prefix . $c->name;
                    },
                    $node->derivingClasses,
                )) . ")\n"
                : ''),
        RoleDecl::class => $pad . 'type role ' . $node->name
            . (\count($node->roles) > 0 ? ' ' . \implode(' ', $node->roles) : '') . "\n",
        TypeSynonymDecl::class => $node->isFamily
            ? (function () use ($pad, $node): string {
                $params = \array_map(
                    static fn ($param): string => dumpDataParam($param),
                    $node->familyParams,
                );

                return $pad . 'type family ' . $node->name
                    . ($params === [] ? '' : ' ' . \implode(' ', $params))
                    . ($node->familyResultKind !== null ? ' :: ' . dumpKindInline($node->familyResultKind) : '')
                    . ($node->familyEquations === []
                        ? "\n"
                        : "\n" . \implode('', \array_map(
                            static fn (array $equation): string => $pad . '  '
                                . dumpTypeInline($equation['lhs']) . ' = '
                                . dumpTypeInline($equation['rhs']) . "\n",
                            $node->familyEquations,
                        )));
            })()
            : $pad . 'type ' . $node->name
                . (\count($node->params) > 0 ? ' ' . \implode(' ', $node->params) : '')
                . ' = ' . dumpTypeInline($node->type) . "\n",
        ClassDecl::class => $pad . 'class ' . $node->name
            . (\count($node->params) > 0 ? ' ' . \implode(' ', \array_map(
                static fn (ClassParam $param): string => $param->name,
                $node->params,
            )) : '') . "\n"
            . ($node->minimalPragma === null ? '' : $pad . '  minimal@'
                . $node->minimalPragmaAfter['types'] . ',' . $node->minimalPragmaAfter['methods']
                . ' ' . $node->minimalPragma . "\n")
            . \implode('', \array_map(
                static function (AssociatedTypeDecl $assoc) use ($pad): string {
                    $params = $assoc->params === [] ? '' : ' ' . \implode(' ', $assoc->params);
                    $kind = $assoc->resultKind !== null
                        ? ' :: ' . dumpKindInline($assoc->resultKind)
                        : '';
                    $default = $assoc->default !== null
                        ? ' = ' . dumpTypeInline($assoc->default)
                        : '';

                    return $pad . '  associated ' . $assoc->name . $params . $kind . $default . "\n";
                },
                $node->associatedTypes,
            ))
            . \implode('', \array_map(
                static fn (ClassMethodSig $method): string => $pad . '  method ' . $method->name
                    . ' :: ' . dumpTypeInline($method->type)
                    . ($method->body !== null ? ' = default' : '') . "\n",
                $node->methods,
            )),
        InstanceDecl::class => $pad . 'instance ' . $node->class . ' ' . dumpTypeInline($node->head) . "\n"
            . \implode('', \array_map(
                static function (AssociatedTypeEquation $eq) use ($pad): string {
                    $args = $eq->lhsArgs === []
                        ? ''
                        : ' ' . \implode(' ', \array_map(
                            static fn (TypeNode $arg): string => dumpTypeInline($arg),
                            $eq->lhsArgs,
                        ));

                    return $pad . '  associated ' . $eq->name . $args
                        . ' = ' . dumpTypeInline($eq->rhs) . "\n";
                },
                $node->associatedEquations,
            )),
        StandaloneDerivingDecl::class => $pad . 'deriving'
            . ($node->strategy !== null ? ' ' . $node->strategy : '')
            . ($node->viaType !== null ? ' via (' . dumpTypeInline($node->viaType) . ')' : '')
            . ' instance ' . $node->className . ' ' . dumpTypeInline($node->head) . "\n",
        ConstructorDecl::class => $pad . 'constructor ' . $node->name
            . ($node->signature !== null ? ' :: ' . dumpTypeInline($node->signature) : '') . "\n"
            . \implode('', \array_map(
                static function (CtorField $field) use ($pad): string {
                    return $pad . '  field ' . $field->name . ' :: '
                        . dumpTypeInline($field->type) . "\n";
                },
                $node->fields,
            )),
        FunctionDecl::class => $pad . 'function ' . $node->name
            . ($node->type !== null ? ' :: ' . dumpTypeInline($node->type) : '')
            . ($node->signatureOnly ? ' signature_only' : '')
            . "\n"
            . ($node->signatureOnly ? '' : \implode('', \array_map(
                static fn (AstNode $param): string => dumpPattern($param, $indent + 1),
                $node->params,
            )) . dump($node->body, $indent + 1)),
        PatternSynonymDecl::class => $pad . 'pattern ' . $node->name
            . ($node->params !== [] ? ' ' . \implode(' ', $node->params) : '')
            . ($node->signature !== null ? ' :: ' . dumpTypeInline($node->signature) : '')
            . ($node->matcher === null
                ? "\n"
                : " =\n" . dumpPattern($node->matcher, $indent + 1))
            . ($node->builder === null
                ? ''
                : $pad . "  where\n" . dump($node->builder, $indent + 1)),
        IntegerLit::class => $pad . 'integer ' . $node->value . "\n",
        DoubleLit::class => $pad . 'float ' . $node->value . "\n",
        TypeAsc::class => $pad . 'type_asc ' . dumpTypeInline($node->type) . "\n"
            . dump($node->expr, $indent + 1),
        ExprHole::class => $pad . "hole\n",
        StringLit::class => $pad . 'string ' . \json_encode($node->value) . "\n",
        CharLit::class => $pad . 'char ' . \sprintf("'\\u{%X}'", $node->value) . "\n",
        Variable::class => $pad . 'variable ' . $node->name . "\n",
        ConstructorRef::class => $pad . 'constructor_ref ' . $node->name . "\n",
        OperatorRef::class => $pad . 'operator_ref ' . $node->name . "\n",
        QualifiedRef::class => $pad . 'qualified_ref ' . $node->module . '.' . $node->name . "\n",
        EvidenceRef::class => $pad . 'evidence_ref ' . $node->class
            . ' ' . dumpTypeInline($node->head)
            . evidenceModuleSuffix($node->evidenceModule) . "\n",
        EvidenceMethod::class => $pad . 'evidence_method ' . $node->class . '.' . $node->method
            . ' evidence=' . $node->evidence
            . ' nullary=' . ($node->methodNullary ? '1' : '0') . "\n"
            . ($node->evidenceInstance === null
                ? ''
                : $pad . '  instance ' . dumpTypeInline($node->evidenceInstance)
                    . evidenceModuleSuffix($node->evidenceModule) . "\n"),
        Apply::class => dumpApply($node, $indent),
        Infix::class => $pad . 'infix ' . $node->operator . "\n"
            . dump($node->left, $indent + 1)
            . dump($node->right, $indent + 1),
        Lambda::class => $pad . "lambda\n"
            . \implode('', \array_map(
                static fn (LambdaParam $param): string => dumpPattern($param->pattern, $indent + 1),
                $node->params,
            ))
            . dump($node->body, $indent + 1),
        LetExpr::class => $pad . "let\n"
            . \implode('', \array_map(
                static fn (Binding $b): string => dumpBinding($b, $indent + 1),
                $node->bindings,
            ))
            . dump($node->body, $indent + 1),
        Where::class => $pad . "where\n"
            . dump($node->expr, $indent + 1)
            . \implode('', \array_map(
                static fn (Binding $b): string => dumpBinding($b, $indent + 1),
                $node->bindings,
            )),
        CaseExpr::class => $pad . "case\n"
            . dump($node->scrutinee, $indent + 1)
            . \implode('', \array_map(
                static fn (Alt $a): string => dumpAlt($a, $indent + 1),
                $node->alts,
            )),
        GuardsExpr::class => $pad . "guards\n"
            . \implode('', \array_map(
                static fn (Guarded $clause): string => dumpGuarded($clause, $indent + 1),
                $node->clauses,
            )),
        Tuple::class => $pad . "tuple\n" . \implode('', \array_map(
            static fn (AstNode $element): string => dump($element, $indent + 1),
            $node->elements,
        )),
        ListLit::class => $pad . "list\n" . \implode('', \array_map(
            static fn (AstNode $element): string => dump($element, $indent + 1),
            $node->elements,
        )),
        RecordCon::class => $pad . 'record_con ' . $node->name . "\n"
            . \implode('', \array_map(
                static function (RecordField $field) use ($pad, $indent): string {
                    return $pad . '  ' . $field->name . " =\n"
                        . dump($field->expr, $indent + 2);
                },
                $node->fields,
            )),
        RecordUpdate::class => $pad . "record_update\n"
            . $pad . "  receiver\n" . dump($node->object, $indent + 2)
            . \implode('', \array_map(
                static function (RecordField $field) use ($pad, $indent): string {
                    return $pad . '  ' . $field->name . " =\n"
                        . dump($field->expr, $indent + 2);
                },
                $node->fields,
            )),
        FieldAccess::class => $pad . 'field_access .' . $node->field . "\n"
            . dump($node->object, $indent + 1),
        ForeignCall::class => $pad . 'foreign_call ' . $node->backend . ' ' . $node->kind . ' '
            . \json_encode($node->path) . ' dispatch=' . $node->dispatch
            . ' io=' . $node->ioWrap->value . "\n"
            . \implode('', \array_map(
                static fn (AstNode $arg): string => dump($arg, $indent + 1),
                $node->args,
            )),
        DoExpr::class => $pad . "do\n"
            . \implode('', \array_map(
                static fn (AstNode $stmt): string => dump($stmt, $indent + 1),
                $node->stmts,
            )),
        DoBind::class => $pad . "do_bind\n"
            . dumpPattern($node->pattern, $indent + 1)
            . dump($node->expr, $indent + 1),
        DoLet::class => $pad . "do_let\n"
            . \implode('', \array_map(
                static fn (DoBind $b): string => dump($b, $indent + 1),
                $node->bindings,
            )),
        DoExprStmt::class => $pad . "do_stmt\n"
            . dump($node->expr, $indent + 1),
        IoAction::class => $pad . "io_action\n"
            . dump($node->expr, $indent + 1),
        IoSequence::class => $pad . "io_sequence\n"
            . \implode('', \array_map(
                static fn (AstNode $stmt): string => dump($stmt, $indent + 1),
                $node->stmts,
            )),
        IoLet::class => $pad . "io_let\n"
            . \implode('', \array_map(
                static fn (Binding $b): string => dumpBinding($b, $indent + 1),
                $node->bindings,
            )),
        IoBind::class => $pad . "io_bind\n"
            . dumpPattern($node->pattern, $indent + 1)
            . dump($node->expr, $indent + 1),
        IoExpr::class => $pad . "io_expr\n"
            . dump($node->expr, $indent + 1),
        IoPure::class => $pad . "io_pure\n"
            . dump($node->expr, $indent + 1),
        IoCase::class => $pad . "io_case\n"
            . dump($node->scrutinee, $indent + 1)
            . \implode('', \array_map(
                static fn (Alt $a): string => dumpAlt($a, $indent + 1),
                $node->alts,
            )),
        IntrinsicCall::class => $pad . 'intrinsic ' . $node->name . "\n"
            . \implode('', \array_map(
                static fn (AstNode $arg): string => dump($arg, $indent + 1),
                $node->args,
            )),
        default => throw new \InvalidArgumentException('unknown ast tag: ' . $node::class),
    };
}

function dumpApply(Apply $node, int $indent): string
{
    $pad = \str_repeat('  ', $indent);
    $binary = binaryConstructorOpApply($node);
    if ($binary !== null) {
        return $pad . 'infix_con ' . $binary['op'] . "\n"
            . dump($binary['left'], $indent + 1)
            . dump($binary['right'], $indent + 1);
    }

    return $pad . "apply\n"
        . dump($node->function, $indent + 1)
        . dump($node->argument, $indent + 1);
}

/** @return ?array{op: string, left: AstNode, right: AstNode} */
function binaryConstructorOpApply(Apply $node): ?array
{
    if (! $node->function instanceof Apply) {
        return null;
    }

    $inner = $node->function;
    if (! $inner->function instanceof ConstructorRef) {
        return null;
    }

    $op = $inner->function->name;
    if (! isConstructorOperator($op)) {
        return null;
    }

    return [
        'op' => $op,
        'left' => $inner->argument,
        'right' => $node->argument,
    ];
}

function dumpPatCon(PatCon $node, int $indent): string
{
    $pad = \str_repeat('  ', $indent);
    if (isConstructorOperator($node->name) && \count($node->args) === 2) {
        return $pad . 'pat_infix_con ' . $node->name . "\n"
            . dumpPattern($node->args[0], $indent + 1)
            . dumpPattern($node->args[1], $indent + 1);
    }

    return $pad . 'pat_con ' . $node->name . "\n"
        . \implode('', \array_map(
            static fn (AstNode $arg): string => dumpPattern($arg, $indent + 1),
            $node->args,
        ));
}

function dumpBinding(Binding $binding, int $indent): string
{
    $pad = \str_repeat('  ', $indent);

    return $pad . "binding\n"
        . dumpPattern($binding->pattern, $indent + 1)
        . dump($binding->value, $indent + 1);
}

function dumpAlt(Alt $alt, int $indent): string
{
    $pad = \str_repeat('  ', $indent);

    return $pad . "alt\n"
        . dumpPattern($alt->pattern, $indent + 1)
        . dump($alt->body, $indent + 1);
}

function dumpGuarded(Guarded $clause, int $indent): string
{
    $pad = \str_repeat('  ', $indent);

    if ($clause->qualifiers !== null) {
        $text = $pad . "guarded\n";
        foreach ($clause->qualifiers as $qualifier) {
            if ($qualifier instanceof GuardBind) {
                $text .= $pad . "  guard_bind\n"
                    . dumpPattern($qualifier->pattern, $indent + 2)
                    . dump($qualifier->expr, $indent + 2);
            } else {
                $text .= $pad . "  guard\n" . dump($qualifier, $indent + 2);
            }
        }

        return $text . dump($clause->body, $indent + 1);
    }

    return $pad . "guarded\n"
        . $pad . "  guard\n"
        . dump($clause->guard, $indent + 2)
        . dump($clause->body, $indent + 1);
}

function dumpPattern(AstNode $node, int $indent): string
{
    $pad = \str_repeat('  ', $indent);

    $text = match ($node::class) {
        PatWild::class => $pad . "pat_wild _\n",
        PatVar::class => $pad . 'pat_var ' . $node->name . "\n",
        PatLit::class => $pad . 'pat_lit ' . (\is_string($node->value) ? \json_encode($node->value) : $node->value) . "\n",
        PatChar::class => $pad . 'pat_char ' . \sprintf("'\\u{%X}'", $node->value) . "\n",
        PatNil::class => $pad . "pat_nil\n",
        PatCons::class => $pad . "pat_cons\n"
            . dumpPattern($node->head, $indent + 1)
            . dumpPattern($node->tail, $indent + 1),
        PatAs::class => $pad . 'pat_as ' . $node->name . "\n"
            . dumpPattern($node->pattern, $indent + 1),
        PatView::class => $pad . "pat_view\n"
            . dump($node->expression, $indent + 1)
            . dumpPattern($node->pattern, $indent + 1),
        PatCon::class => dumpPatCon($node, $indent),
        PatTuple::class => $pad . "pat_tuple\n" . \implode('', \array_map(
            static fn (AstNode $element): string => dumpPattern($element, $indent + 1),
            $node->elements,
        )),
        PatRecord::class => $pad . 'pat_record ' . $node->name . "\n"
            . \implode('', \array_map(
                static function (PatField $field) use ($pad, $indent): string {
                    return $pad . '  ' . $field->name . " =\n"
                        . dumpPattern($field->pattern, $indent + 2);
                },
                $node->fields,
            )),
        default => throw new \InvalidArgumentException('unknown pattern tag: ' . $node::class),
    };

    if ($node->patternType !== null) {
        $text .= $pad . '  pat_type ' . dumpTypeInline($node->patternType) . "\n";
    }

    return $text;
}

/** DataKinds: dump a `data` parameter, e.g. `c` or `(c :: Color)`. */
function dumpDataParam(DataParam $param): string
{
    if ($param->kind instanceof KindInfer) {
        return $param->name;
    }

    return '(' . $param->name . ' :: ' . dumpKindInline($param->kind) . ')';
}

function dumpKindInline(KindNode $node): string
{
    return match ($node::class) {
        KindType::class => 'Type',
        KindCon::class => $node->name,
        KindArrow::class => dumpKindInline($node->from) . ' -> ' . dumpKindInline($node->to),
        default => throw new \InvalidArgumentException('unknown kind: ' . $node::class),
    };
}

/**
 * Name of the synthetic constructor that carries a multi-parameter instance
 * head: `instance Both Int Bool` is stored as `__InstanceHead Int Bool` so the
 * whole head stays one type application for matching, indexing and evidence.
 */
function instanceHeadMarker(): string
{
    return '__InstanceHead';
}

/**
 * The namespace the compiler writes an action entry's worker into.
 *
 * One spelling for the module that creates the worker and for every importer that calls it
 * (`IR\Callables\workerName()`), and a name no source declaration may use — that reservation is
 * what lets a `__w_` call be read as a worker call wherever the callee's declaration is not at
 * hand.
 */
function generatedWorkerPrefix(): string
{
    return '__w_';
}

/**
 * @param list<TypeNode> $args
 */
function instanceHeadFromArgs(array $args): TypeNode
{
    if ($args === []) {
        return new TypeUnit();
    }
    if (\count($args) === 1) {
        return $args[0];
    }

    return new TypeApp(new TypeCon(instanceHeadMarker()), $args);
}

function isInstanceHeadMarker(TypeNode $type): bool
{
    return $type instanceof TypeApp
        && $type->con instanceof TypeCon
        && $type->con->name === instanceHeadMarker();
}

/** Dump a surface type AST (not TypeExpr — that uses Types\typeToString). */
/**
 * The module an evidence node's instance was declared in, when it is a project instance: two
 * modules can declare instances with one spelled head, so the module is what tells their evidence
 * symbols apart. An instance imported from another module has none of its own to name here.
 */
function evidenceModuleSuffix(?string $module): string
{
    return $module === null ? '' : ' module=' . $module;
}

function dumpTypeInline(TypeNode $node): string
{
    return match ($node::class) {
        TypeVar::class => $node->name,
        TypeUnit::class => '()',
        TypeCon::class => $node->name,
        TypePromoted::class => "'" . $node->name,
        TypeStringLit::class => \json_encode($node->value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        TypeCharLit::class => \sprintf("'\\u{%X}'", $node->value),
        TypeNatLit::class => ($node->negative ? '-' : '') . $node->digits,
        TypeQualified::class => $node->module . '.' . $node->name,
        TypeApp::class => (static function () use ($node): string {
            if (
                $node->con instanceof TypeCon
                && $node->con->name === 'List'
                && \count($node->args) === 1
            ) {
                return '[' . dumpTypeInline($node->args[0]) . ']';
            }

            if (isInstanceHeadMarker($node)) {
                return \implode(' ', \array_map(
                    static fn (TypeNode $arg): string => dumpTypeInline($arg),
                    $node->args,
                ));
            }

            if (
                $node->con instanceof TypeCon
                && isConstructorOperator($node->con->name)
                && \count($node->args) === 2
            ) {
                return dumpTypeInline($node->args[0]) . ' ' . $node->con->name . ' ' . dumpTypeInline($node->args[1]);
            }

            return dumpTypeInline($node->con) . ' ' . \implode(' ', \array_map(
                static fn (TypeNode $arg): string => dumpTypeInline($arg),
                $node->args,
            ));
        })(),
        TypeKindAnnot::class => '(' . $node->name . ' :: ' . dumpKindInline($node->kind) . ')',
        TypeArrow::class => dumpTypeDomain($node->from) . ' -> ' . dumpTypeInline($node->to),
        TypeConstrained::class => \implode(', ', \array_map(
            static fn (TypeNode $constraint): string => dumpTypeInline($constraint),
            $node->constraints,
        )) . ' => ' . dumpTypeInline($node->body),
        TypeForall::class => 'forall ' . \implode(' ', \array_map(
            static fn (string $binder, ?KindNode $kind): string => $kind === null
                ? $binder
                : '(' . $binder . ' :: ' . dumpKindInline($kind) . ')',
            $node->binders,
            $node->kinds,
        )) . '. ' . dumpTypeInline($node->body),
        default => throw new \InvalidArgumentException('unknown type: ' . $node::class),
    };
}

/** An arrow's domain keeps its parentheses only around a quantifier. */
function dumpTypeDomain(TypeNode $node): string
{
    return $node instanceof TypeForall ? '(' . dumpTypeInline($node) . ')' : dumpTypeInline($node);
}

/**
 * Name the file a tree is written in, so a diagnostic or a frame lands in it.
 *
 * A node built by desugaring starts out with no file: it is written where the
 * construct it came from is.
 */
function markSourceFile(AstWalkable $root, string $path): void
{
    $seen = [];
    markSourceFileBelow($root, $path, $seen);
}

/** @param array<int, true> $seen */
function markSourceFileBelow(AstWalkable $root, string $path, array &$seen): void
{
    if ($root instanceof AstNode) {
        if (isset($seen[\spl_object_id($root)])) {
            return;
        }

        $seen[\spl_object_id($root)] = true;
        $root->sourceFile ??= $path;
    }

    foreach ($root->childValues() as $child) {
        foreach (\is_array($child) ? $child : [$child] as $value) {
            if ($value instanceof AstWalkable) {
                markSourceFileBelow($value, $path, $seen);
            }
        }
    }
}
