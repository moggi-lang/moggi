<?php declare(strict_types=1);

namespace Moggi\Semantics\Types;

use Moggi\IR;
use Moggi\Syntax\Ast;

use function Moggi\Syntax\isSafeName;

function evidenceFunctionName(string $className, Ast\TypeNode $head, string $module = ''): string
{
    $name = '__ev_' . evidenceNamePart($className) . '_' . evidenceHeadSuffix($head);

    return $module === '' ? $name : $name . '__m_' . evidenceModuleSuffix($module);
}

/**
 * Name part for the module an instance is declared in.
 *
 * A head spells only the names the instance writes, so two modules declaring
 * their own `WriterT` produce one spelling for two different instances. The
 * module is what tells them apart, and it is hashed because a module name holds
 * dots no target identifier can carry.
 */
function evidenceModuleSuffix(string $module): string
{
    return \substr(\hash('xxh3', $module), 0, 10);
}

/**
 * One name spelled into an evidence symbol: itself when a target can spell it
 * (`Eq`, `Shape`), otherwise a digest of it (`class Label' a where`).
 *
 * A digest rather than a mangled spelling, because a mangled one can land on a
 * real name — collapsing `Label'` onto `Label_` — and two instantiations must
 * not share one evidence function.
 */
function evidenceNamePart(string $name): string
{
    return isSafeName($name) ? $name : 'h_' . \substr(\hash('sha256', $name), 0, 16);
}

function evidenceHeadSuffix(Ast\TypeNode $head): string
{
    if (Ast\isInstanceHeadMarker($head)) {
        $parts = [];
        foreach ($head->args as $arg) {
            $part = evidenceHeadArgSuffix($arg);
            if ($part === null) {
                return hashedEvidenceHeadSuffix($head);
            }
            $parts[] = $part;
        }

        return \implode('_', $parts);
    }

    if (isSimpleEvidenceHead($head)) {
        if ($head instanceof Ast\TypeApp && $head->con instanceof Ast\TypeCon) {
            return $head->con->name . '_' . \count($head->args);
        }

        return $head->name;
    }

    return hashedEvidenceHeadSuffix($head);
}

/**
 * Name part for one argument of a multi-parameter instance head. Only the
 * spellings that read as themselves (`Int`, `a`, `'Red`) are used; anything
 * applied or qualified falls back to the hash, so the name stays unique.
 */
function evidenceHeadArgSuffix(Ast\TypeNode $arg): ?string
{
    if ($arg instanceof Ast\TypeVar && isSafeName($arg->name)) {
        return $arg->name;
    }

    if ($arg instanceof Ast\TypeCon && isSafeName($arg->name)) {
        return $arg->name;
    }

    if ($arg instanceof Ast\TypePromoted && isSafeName($arg->name)) {
        return 'p_' . $arg->name;
    }

    return null;
}

function hashedEvidenceHeadSuffix(Ast\TypeNode $head): string
{
    return 'h_' . \substr(\hash('sha256', canonicalTypeKey($head)), 0, 16);
}

/**
 * Whether the head spells itself in the symbol: a name `isSafeName` accepts
 * (`Int`, `Maybe a`), or one applied to type variables.
 *
 * `data Foo'` is a legal name whose prime no target alphabet has, and every
 * symbol that has to be built from a name the target cannot spell takes the
 * hash instead — a mangled spelling would collapse `Foo'` onto a real `Foo_`,
 * giving two instances one evidence function.
 */
function isSimpleEvidenceHead(Ast\TypeNode $head): bool
{
    if ($head instanceof Ast\TypeCon && isSafeName($head->name)) {
        return true;
    }

    if ($head instanceof Ast\TypeApp && $head->con instanceof Ast\TypeCon) {
        if (! isSafeName($head->con->name)) {
            return false;
        }
        foreach ($head->args as $arg) {
            if (! $arg instanceof Ast\TypeVar) {
                return false;
            }
        }

        return true;
    }

    return false;
}

/** IR name for an instance method so multiple instances in one module do not collide. */
function instanceMethodIrName(
    string $className,
    Ast\TypeNode $head,
    string $methodName,
    string $module = '',
): string
{
    return evidenceFunctionName($className, $head, $module) . '_' . instanceMethodIrSuffix($methodName);
}

/**
 * Identifier-safe suffix for a method name.
 *
 * A class method is spelled either as a small identifier or as an operator
 * (`parseClassMethodName`), so a spellable name is the suffix itself and every
 * operator is byte-encoded behind an upper-case `Op` marker: `==` → `Op3d3d`.
 *
 * The marker is what keeps the two spellings apart. A small identifier never
 * starts upper-case, so no method name can be spelled `Op<hex>`; whereas both
 * shapes this replaced could be — the operator words gave `==` and a method
 * named `eq` one symbol, and a per-character escape gives `==` and a method
 * named `_3d_3d` one symbol, collapsing two methods of an instance onto a
 * single definition.
 */
function instanceMethodIrSuffix(string $methodName): string
{
    if (isSafeName($methodName)) {
        return $methodName;
    }

    return 'Op' . \bin2hex($methodName);
}

function canonicalTypeKey(Ast\TypeNode $type): string
{
    $normalize = static function (Ast\TypeNode $node) use (&$normalize): array {
        return match ($node::class) {
            Ast\TypeCon::class => [
                'tag' => 'type_con',
                'name' => $node->name,
                'args' => [],
            ],
            Ast\TypeVar::class => ['tag' => 'type_var', 'name' => $node->name],
            Ast\TypeKindAnnot::class => ['tag' => 'type_var', 'name' => $node->name],
            Ast\TypeQualified::class => [
                'tag' => 'type_qualified',
                'module' => $node->module,
                'name' => $node->name,
            ],
            Ast\TypeApp::class => [
                'tag' => 'type_app',
                'con' => $normalize($node->con),
                'args' => \array_map($normalize, $node->args),
            ],
            Ast\TypeArrow::class => [
                'tag' => 'type_arrow',
                'from' => $normalize($node->from),
                'to' => $normalize($node->to),
            ],
            Ast\TypeStringLit::class => [
                'tag' => 'type_string_lit',
                'value' => $node->value,
            ],
            Ast\TypeCharLit::class => [
                'tag' => 'type_char_lit',
                'value' => $node->value,
            ],
            Ast\TypeNatLit::class => [
                'tag' => 'type_nat_lit',
                'digits' => $node->negative ? '-' . $node->digits : $node->digits,
            ],
            Ast\TypePromoted::class => [
                'tag' => 'type_promoted',
                'name' => $node->name,
            ],
            default => ['tag' => surfaceTypeTag($node)],
        };
    };

    return \json_encode($normalize($type), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        ?: \serialize($type);
}

function typeAstToArray(Ast\TypeNode $type): array
{
    return match ($type::class) {
        Ast\TypeCon::class => ['tag' => 'type_con', 'name' => $type->name],
        Ast\TypeVar::class => ['tag' => 'type_var', 'name' => $type->name],
        Ast\TypeKindAnnot::class => [
            'tag' => 'type_kind_annot',
            'name' => $type->name,
            'kind' => \Moggi\Syntax\Ast\dumpKindInline($type->kind),
        ],
        Ast\TypeQualified::class => [
            'tag' => 'type_qualified',
            'module' => $type->module,
            'name' => $type->name,
        ],
        Ast\TypeApp::class => [
            'tag' => 'type_app',
            'con' => typeAstToArray($type->con),
            'args' => \array_map(typeAstToArray(...), $type->args),
        ],
        Ast\TypeArrow::class => [
            'tag' => 'type_arrow',
            'from' => typeAstToArray($type->from),
            'to' => typeAstToArray($type->to),
        ],
        Ast\TypeStringLit::class => [
            'tag' => 'type_string_lit',
            'value' => $type->value,
        ],
        Ast\TypeCharLit::class => [
            'tag' => 'type_char_lit',
            'value' => $type->value,
        ],
        Ast\TypeNatLit::class => [
            'tag' => 'type_nat_lit',
            'digits' => $type->negative ? '-' . $type->digits : $type->digits,
        ],
        Ast\TypePromoted::class => [
            'tag' => 'type_promoted',
            'name' => $type->name,
        ],
        default => ['tag' => surfaceTypeTag($type)],
    };
}

/**
 * Wire tag for the surface type AST nodes that carry no payload the evidence
 * naming scheme needs to distinguish.
 */
function surfaceTypeTag(Ast\TypeNode $type): string
{
    return match ($type::class) {
        Ast\TypeUnit::class => 'type_unit',
        Ast\TypeConstrained::class => 'type_constrained',
        Ast\TypeQualified::class => 'type_qualified',
        default => throw new \InvalidArgumentException('unsupported type AST node `' . $type::class . '`'),
    };
}

/** @return IR\FnRef */
function evidenceRefOperand(string $className, Ast\TypeNode $head, string $module = ''): IR\FnRef
{
    return new IR\FnRef(
        evidenceFunctionName($className, $head, $module),
        $className,
        typeAstToArray($head),
    );
}
