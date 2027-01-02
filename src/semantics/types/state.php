<?php declare(strict_types=1);

namespace Moggi\Semantics\Types;

use Moggi\Modules\InstanceWorld;
use Moggi\Semantics\Kinds;
use Moggi\Semantics\TypeExpr\Scheme;
use Moggi\Semantics\TypeExpr\Type;
use Moggi\Syntax\Ast;

final class TypeCheckState
{
    /**
     * Span of the top-level declaration currently being checked.
     *
     * Diagnostics raised from declaration-level checks often have no node of their own to point at —
     * a duplicate constructor, a constraint arity error, a desugared match that exists only in the
     * IR-shaped AST. `typeFail` falls back to this span so such a diagnostic still points at a
     * source line instead of rendering against line 0.
     *
     * @var array{line: int, col: int, endCol: int}
     */
    public array $declSpan = ['line' => 0, 'col' => 0, 'endCol' => 0];

    /** @var array<string, Type> */
    public array $subst = [];

    /**
     * The backend this module is being checked for. A foreign import or type
     * names one backend; it is active only when that is this one.
     */
    public string $compileBackend = 'php';

    /**
     * The module being checked, as its program declares it.
     *
     * A declaration's facts belong to the module that wrote them — two modules may each
     * declare a foreign type named `Path` against different host types — so anything that
     * registers or reads such a fact keys it by this name. A program with no module header
     * keeps the empty name, which is one module for that purpose.
     */
    public string $module = '';

    /**
     * Entry modules of the compilation this check belongs to.
     *
     * @var array<string, true>
     */
    public array $entryModules = [];

    /** @var array<string, Scheme> */
    public array $env = [];

    /**
     * Registered data types, keyed by type-constructor name. `result` is the
     * type constructor applied to its parameters; the remaining keys are set
     * by whichever registration path created the entry (a declared `data`, a
     * bootstrapped primitive, or a `foreign type`).
     *
     * @var array<string, array{
     *   params: list<string>,
     *   result: Type,
     *   constructors: array<string, array<string, mixed>>,
     *   paramKinds?: array<string, Kinds\Kind>,
     *   newtype?: bool,
     *   primitive?: true,
     *   foreign?: array{backend: string, hostType: string},
     *   decl?: Ast\DataDecl
     * }>
     */
    public array $data = [];

    /**
     * Data declarations by declaring module and type name, including types an
     * import list hides or reaches only through a qualified import. A module may
     * define its own type with the same short name; this table lets a type that
     * carries its declaring module find the declaration it names.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    public array $moduleData = [];

    /**
     * Type synonyms: name → `{params: list<string>, rhs: TypeNode}`.
     *
     * @var array<string, array{params: list<string>, rhs: Ast\TypeNode}>
     */
    public array $typeSynonyms = [];

    /**
     * Declarations a synonym's body names but the importer does not.
     *
     * `type a <=? b = OrdCond (Compare a b) …` is one declaration, yet
     * expanding it where it was imported needs `OrdCond`'s equations, which
     * the importer never imported. Those entries travel with the synonym and
     * are read for reduction and expansion only: they are not names in scope,
     * so a program cannot spell them without importing their module.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $supportTypes = [];

    /** @var array<string, string> */
    public array $qualifiedModules = [];

    /** @var array<string, array<string, array{module: string, namespace: string, phpName: string}>> */
    public array $qualifiedOrigins = [];

    /**
     * Schemes for `import M as P` names, keyed by prefix then name.
     * Kept separate from `$env` so local bindings that shadow an imported
     * name (e.g. NonEmpty.span vs Data.List.span) do not change `P.name`.
     *
     * @var array<string, array<string, Scheme>>
     */
    public array $qualifiedEnv = [];

    /**
     * The data declarations and synonyms each import prefix reaches, keyed by
     * prefix then type name. Keeping these apart from `$data` is what lets
     * `Data.Monoid.First` and `Data.Semigroup.First` resolve to different
     * declarations even though a bare spelling denotes only one of them.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    public array $qualifiedData = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    public array $qualifiedTypeSynonyms = [];

    /** @var array<string, mixed> */
    public array $intrinsicWrappers = [];

    /**
     * Declaring module's own scope, per module that declares classes with
     * default method bodies.
     *
     * A default body is re-checked at every instance site, in the instance's
     * module; it must resolve names the way it did where it was written.
     *
     * @var array<string, array<string, Scheme>>
     */
    public array $classModuleScopes = [];

    /**
     * Module whose default body is being checked, and the names that body must
     * resolve there.
     *
     * A default body is copied into the instance's AST, but its references
     * belong to the declaring module. Recording that here lets name resolution
     * write the declaring module into `Variable::$resolvedOrigin`, which lowering
     * follows instead of the instance module's same-named binding.
     *
     * @var array<string, string> name => declaring module
     */
    public array $defaultBodyOrigins = [];

    /** @var array<string, string> */
    public array $constructorRenames = [];

    /** @var array<string, array{params: list<array<string, mixed>>, methods: array<string, array<string, mixed>>, superclasses: list<Ast\AstNode>, associatedTypes?: array<string, array<string, mixed>>}> */
    public array $classes = [];

    /**
     * `class name => declared parameter kinds`, derived from {@see $classes}.
     *
     * A kind walk asks for the declared parameter kinds of a class named by a
     * constraint, and a walk builds a context at every step of the way -- once
     * per type argument of every signature the module mentions. Reading them off
     * the classes each time made that a walk over the whole class table (every
     * class the library declares) instead of a lookup, so it is computed once per
     * class table and dropped whenever `$classes` changes.
     *
     * @var ?array<string, list<Kinds\Kind>>
     */
    public ?array $classParamKindsCache = null;

    /**
     * `role id => the method that fulfils it`, derived from {@see $classes}.
     *
     * The roles cost a walk over the class table to find, and a literal or a `do` block asks on every
     * occurrence, so the answer is computed once and dropped whenever `$classes` changes (the same
     * shape as {@see $classParamKindsCache}).
     *
     * @var ?array{methods: array<string, string>, classes: array<string, string>}
     */
    public ?array $roleMethodsCache = null;

    /**
     * Operand types an infix rewrite hands to the call path, keyed by node id.
     *
     * `inferInfix`'s fall-through infers both operands before it can tell whether the infix is a
     * call to an instance method, and the rewrite that follows goes through `inferApply`, which
     * would infer both of them again. See {@see inferRewrittenInfixFromOperands}. Entries live only
     * across that one call: the rewrite sets them and `inferApply` consumes them.
     *
     * @var array<int, Type>
     */
    public array $knownOperandTypes = [];

    /**
     * Associated type families keyed by family name in the current scope.
     * Identity is conceptually (ClassId, familyName); ClassId ≈ class name
     * in-scope (import resolution uniquifies class names).
     *
     * @var array<string, array{class: string, params: list<string>, resultKind: Kinds\Kind, kind: Kinds\Kind}>
     */
    public array $associatedFamilies = [];

    /**
     * Associated type equations indexed by class then family name.
     *
     * @var array<string, array<string, list<array{lhsArgs: list<Ast\TypeNode>, rhs: Ast\TypeNode, module: string}>>>
     */
    public array $associatedEquations = [];

    /** @var array<string, true> */
    public array $instanceMethodNames = [];

    /**
     * Names two imports brought in as different entities.
     *
     * Importing them is legal; naming one is not, so the error is raised where
     * the name is used or re-exported, not where it was imported.
     *
     * @var array<string, array{origins: list<string>}>
     */
    public array $ambiguousImports = [];

    /**
     * Value names this module declares itself.
     *
     * An instance in the module provides a specialized scheme under each class
     * method's name, and that must not take the slot of a declaration the module
     * already has: `Data.Map`'s `toList :: Map k v -> [(k, v)]` is its own
     * function, not the `Foldable (Map k)` instance's `Map k a -> [a]`.
     *
     * @var array<string, true>
     */
    public array $localDeclNames = [];

    /** @var array<string, Kinds\Kind> */
    public array $kindEnv = [];

    /**
     * The same table cut by applied arity: `kindEnvByArity[name][n]` is the
     * kind of `Name` applied to `n` arguments, or null where no declaration
     * says. Two types may share a name and differ in arity (`Product a` and
     * `Product f g`), and the flat table can hold only one of them; a use site
     * always knows how many arguments it applies, so it can ask the right one.
     *
     * @var array<string, array<int, \Moggi\Semantics\Kinds\Kind>>
     */
    public array $kindEnvByArity = [];

    /**
     * The kind table cut by declaring module: `kindEnvByModule[module][name]` is
     * the kind `module` declared `name` with. A local declaration shadows an
     * imported name (`type TypeRep = …` beside base's `TypeRep`), which removes
     * the name from the unqualified tables above; a qualified reference still
     * names the imported declaration and still needs its kind.
     */
    public array $kindEnvByModule = [];

    /**
     * DataKinds: promoted data constructors keyed by name.
     * - Nullary: `{data: string}` — kind is the parent datatype.
     * - With fields: `{data: string, argKinds: list<Kind>}` — unsaturated kind is
     *   `argKinds[0] -> … -> data` (e.g. InfixI :: Associativity -> FixityI).
     *
     * @var array<string, array{data: string, argKinds?: list<Kinds\Kind>}>
     */
    public array $promoted = [];

    /** @var array<string, Kinds\Kind|null> */
    public array $varKinds = [];

    /**
     * Kind-variable substitution for the current elaboration scope
     * (type apps, signatures, data/class registration).
     *
     * @var array<string, Kinds\Kind>
     */
    public array $kindSubst = [];

    /** Fresh counter for internal kind variables (`k0`, `k1`, …). */
    public int $kindFresh = 0;

    /** @var list<array{evidenceName: string, methods: array<string, string>, headAst: Ast\TypeNode, className: string, contextParams: list<string>}> */
    public array $instanceEvidence = [];

    /**
     * Instance methods that may need IR-name uniquification when several
     * instances in the same module define the same surface method (e.g. `==`).
     *
     * @var list<array{fn: Ast\FunctionDecl, evidenceIndex: int, surfaceName: string}>
     */
    public array $instanceMethodsPendingUniq = [];

    /** @var array<string, array<string, mixed>> */
    public array $constraintMethods = [];

    /** @var array<string, true> */
    public array $constraintMethodAmbiguities = [];

    /**
     * The dictionaries an ambiguous method name could come from, in the order
     * they were registered.
     *
     * `negate` while both `Num a` and `Num b` are in scope cannot be resolved by
     * name, and is still only resolvable where the argument says which one is
     * meant. Keeping the candidates is what lets that use site decide.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    public array $constraintMethodCandidates = [];

    /** @var array<string, string> */
    public array $classMethodOwners = [];

    /** @var array<string, true> */
    public array $classMethodAmbiguities = [];

    /** @var array<string, bool> */
    public array $instanceLookupCache = [];

    /** @var array<string, bool> */
    public array $erasedContextClasses = [];

    /** @var array<string, list<string>> */
    public array $projectInstanceContextEvidence = [];

    /** @var array<string, array<string, array<string, true>>> */
    public array $coercionAmbientEdges = [];

    /** @var array<string, DataRole> */
    public array $constructorPositionRoles = [];

    /**
     * Heads that do not match an instance, keyed by class + head shape. The key
     * normalizes type variables away, so only the negative answer is reusable:
     * a mapping binds the head's own variables, and those differ per use.
     *
     * @var array<string, null>
     */
    public array $instanceMappingCache = [];

    /** @var list<array<string, Type>> */
    public array $substStack = [];

    /**
     * The dictionaries of the declaration currently being checked: one owner for
     * what it takes and what its body resolves against. `checkFunction` installs
     * it before the body is inferred and clears it afterwards, so a nested
     * declaration cannot inherit another's vocabulary.
     */
    public ?DeclarationAllocation $allocation = null;

    /** @var list<Ast\PendingConstraint> */
    public array $ambientConstraints = [];

    /** @var array<string, list<Ast\PendingConstraint>> */
    public array $ambientConstraintsByClass = [];

    /** @var (callable(Type, Type): string)|null */
    public mixed $unifyMessage = null;

    public ?string $programModuleBackend = null;

    /** @var array<string, true> */
    public array $declaredTypeNames = [];

    /**
     * The module's data declarations by canonical name, as the module starts
     * registering them.
     *
     * A record field may name a data type declared further down the same module.
     * Its head is not registered yet, so {@see \Moggi\Semantics\Kinds\kindOfTypeConHead()}
     * answers the field's kind from the declaration itself, which is the kind the
     * declaration's own registration would record.
     *
     * @var array<string, Ast\DataDecl>
     */
    public array $pendingDataDecls = [];

    /**
     * Type synonyms declared in the current module that have not been registered
     * yet. A synonym may be used before its own declaration; registering it on
     * first reference gives the use its real arity and body.
     *
     * @var array<string, Ast\TypeSynonymDecl>
     */
    public array $pendingTypeSynonymDecls = [];

    /** @var array<string, true> */
    public array $pendingTypeSynonymRegistering = [];

    /**
     * The instance world this module is checked against — the prepared
     * project's, or the module's own at the single-module boundary.
     *
     * Installed by `applyImportContext` from the context's named world, and the
     * one producer of the two indexes below. The checked program publishes its
     * identity; nothing downstream re-derives it.
     */
    public ?InstanceWorld $instanceWorld = null;

    /** @var array<string, list<array<string, mixed>>> */
    public array $projectInstancesByClass = [];

    /** @var array<string, array<string, list<array<string, mixed>>>> */
    public array $projectInstancesByClassHead = [];

    /** @var array<string, true> type names the visible instances declare in more than one module */
    public array $ambiguousTypeNames = [];

    public ?string $currentModule = null;

    /** @var list<array{class: string, head: Type, module: string}> */
    public array $checkedInstances = [];

    /**
     * When true, instance method checking prefers polymorphic class-method
     * dispatch (pending constraints + solver) over ambient constraintMethods
     * projections and monomorphic self-binding. Used by stock deriving so
     * field `(==)` calls require `Eq τ` via the solver.
     */
    public bool $stockDeriving = false;

    /**
     * Head type of the instance whose method bodies are being checked.
     *
     * An operand at that type is the instance's own value, so a method the
     * instance provides has to dispatch through the instance's own dictionary:
     * `(/=) x y = case x == y of …` compares `Pair a` with `Eq (Pair a)`, and a
     * host operator would compare the representation and ignore the instance.
     */
    public ?Type $instanceHeadInScope = null;

    /**
     * Method names the instance in scope provides, including its superclasses'
     * methods: exactly the references that instance's own dictionary can answer.
     *
     * @var array<string, true>
     */
    public array $instanceOwnMethods = [];

    /**
     * The method whose body is being checked, when it belongs to an instance.
     *
     * A bare reference to it denotes the instance's own method (`m` inside
     * `instance C a => C [a]` has type `[a] -> [a]`). An applied reference is
     * left at the class's general scheme instead, so a recursive call through
     * the instance context (`show x` at `Show a` inside `Show [a]`) still
     * resolves at the context's type.
     */
    public ?string $instanceSelfMethod = null;

    /** The class's general scheme for {@see $instanceSelfMethod}. */
    public ?\Moggi\Semantics\TypeExpr\Scheme $instanceSelfScheme = null;

    /** @var list<Ast\ExprHole> */
    public array $holes = [];

    /**
     * `[]` and `c : cs` patterns whose scrutinee is still an unbound flexible
     * type variable: the same pattern fits a list and a `String`, so the
     * choice is postponed until the body (or generalisation) settles the
     * variable's type. Keyed by variable name.
     *
     * @var array<string, list<array{node: Ast\AstNode, kind: string, headType?: Type, tailType?: Type}>>
     */
    public array $deferredPatterns = [];

    /**
     * Type variables that belong to a restricted (monomorphic) declaration.
     *
     * base settles such a declaration at the end of the module, so a use site
     * anywhere may still pin one of its variables: `n = 1 + 1` is an `Int` when
     * a later `m :: Int; m = n` says so.
     *
     * @var array<string, true>
     */
    public array $restrictedVars = [];

    /**
     * Rigid (skolem) type variables: the fresh skolems a declared signature's
     * variables become while the body they quantify is checked. A rigid
     * variable unifies only with itself; it never takes a substitution, so a
     * body cannot pin a signature variable to a concrete type or merge two
     * of them. A flexible variable may still be bound *to* a rigid one (that
     * is how parameters take their types). Installed per declaration around
     * body checking and restored after; each skolem's name carries its
     * source spelling for diagnostics (see `skolemTypeVarBase`).
     *
     * @var array<string, true>
     */
    public array $rigidVars = [];

    /**
     * Pairs of variables a written `~` constraint identified, keyed
     * `"a\0b"` in both orders.
     *
     * An instance head's variables are skolems, so two of them cannot be
     * unified; `instance a ~ b => Enum (a :~: b)` says they are nevertheless one
     * type for that instance, and {@see equalityGiven} answers `unify` from
     * here. The pairs are scoped like the instance's own checks, so they are
     * part of an instance snapshot.
     *
     * @var array<string, true>
     */
    public array $equalityGivens = [];

    /**
     * Local equality assumptions a GADT pattern match introduced, keyed by the
     * variable they refine: `Lit :: Int -> Expr Int` matched at `Expr a` puts
     * `a ~ Int` here for the rest of that alternative.
     *
     * {@see prune()} follows these exactly as it follows `$subst`, so every
     * consumer of a type sees the refined form without asking. The scope is one
     * alternative; see {@see \Moggi\Semantics\Types\gadtPatternSnapshot()}.
     *
     * @var array<string, Type>
     */
    public array $gadtEqualities = [];

    /**
     * Existential skolems the pattern matches of the declaration being checked
     * introduced. None of them may reach the declaration's own type: a type the
     * match invented has no meaning outside it.
     *
     * @var array<string, true>
     */
    public array $gadtExistentials = [];

    /**
     * Ambient constraints GADT patterns contributed, in the order they were
     * introduced. A function's parameters are bound before the declaration's own
     * method table is installed, so these are installed again once it is.
     *
     * @var list<Ast\PendingConstraint>
     */
    public array $gadtAmbientConstraints = [];

    /**
     * Source spelling → skolem name for the signature variables a body is
     * checked against. Type variables are global by spelling: a nested
     * annotation writing the same name means the same variable, and evidence
     * lookup matches it by pruned name. Renaming only the declaration's own
     * signature would sever that sharing (a nested `Num a` would no longer
     * meet the outer `Num a$sk`), so while the scope is installed every
     * spelling parsed from annotations resolves to the one skolem — the
     * sharing stays exactly as without skolems, only rigid. A nested
     * declaration with its own signature overwrites the entries it binds
     * (lexical shadowing) and restores them after. Installed per declaration
     * around body checking and restored after, together with {@see $rigidVars}.
     *
     * @var array<string, string>
     */
    public array $skolemScope = [];

    /** @var array<string, Type> how a use site solved a restricted variable */
    public array $restrictedSolutions = [];

    /**
     * Steps that settled an obligation without unification, in the order they
     * ran: the checked core publishes them as residuals with their provenance.
     *
     * `decl` is the owning declaration's object id, the same key
     * {@see $checkedSchemes} uses, or null when the pass ran with no owner. A
     * span would be the wrong key: declarations the checker synthesized share
     * `0:0`, and two nodes can share one span.
     *
     * @var list<array{decl: ?int, wanted: string, decision: string, provenance: string}>
     */
    public array $defaultingLog = [];

    /**
     * The scheme this check settled, per checked declaration (`spl_object_id`
     * of the `FunctionDecl`), for the duration of one check.
     *
     * `env` is keyed by name and a later writer can take the name over — a
     * module that declares a value a class method already has (`Data.Map.null`
     * beside `Foldable.null`) and then checks an instance of that class finds
     * the instance method's scheme under `null` at the end. A product that
     * publishes a declaration's checked answer reads this map, not `env`.
     *
     * @var array<int, Scheme>
     */
    public array $checkedSchemes = [];

    /**
     * The kinds this check fixed for each checked declaration's own type parameters, per
     * `spl_object_id` of the `FunctionDecl`.
     *
     * Captured while the declaration's kind scope is live: `Kinds\pushKindScope()` restores it once
     * the signature is done, so by the end of the check the scope no longer says whose kinds these
     * were. The checked core publishes the map; nothing else reads it.
     *
     * @var array<int, array<string, string>>
     */
    public array $checkedParameterKinds = [];


    /** @var list<array<string, mixed>> restricted declarations waiting for the module end */
    public array $deferredRestricted = [];

    /**
     * Imported (and re-exported) value names → `Module::name` from codegen.
     *
     * @var array<string, string>
     */
    public array $externalFns = [];

    /** Fresh counter for local binder ids (LSP rename/refs). */
    public int $nextBinderId = 0;

    /**
     * The lexical scope, innermost frame last: each frame maps a spelling to the binder identity
     * that spelling means *in it*.
     *
     * A local binder is stored in the environment under its identity, never under its spelling, so a
     * lookup that finds a name here is answered by that frame's identity and by nothing else. Two
     * binders of one spelling are therefore two environment entries, not one entry overwritten — the
     * old shape could only answer the innermost by name, and answered a stale one when an
     * environment copy outlived its binding.
     *
     * @var list<array<string, int>>
     */
    public array $binderScopes = [];

    /** Open a frame; every binding made until the matching pop belongs to it. */
    public function pushBinderScope(): void
    {
        $this->binderScopes[] = [];
    }

    /** Close the innermost frame. */
    public function popBinderScope(): void
    {
        \array_pop($this->binderScopes);
    }

    /** Record that, in the current frame, this spelling means this binder. */
    public function registerBinder(string $name, int $id): void
    {
        if ($this->binderScopes === []) {
            throw new \LogicException(
                "the checker bound `{$name}` with no scope open; a binding must belong to a frame",
            );
        }

        $this->binderScopes[\count($this->binderScopes) - 1][$name] = $id;
    }

    /** The identity this spelling means here, or null when no local binder of that spelling is in scope. */
    public function resolveBinder(string $name): ?int
    {
        for ($i = \count($this->binderScopes) - 1; $i >= 0; --$i) {
            if (isset($this->binderScopes[$i][$name])) {
                return $this->binderScopes[$i][$name];
            }
        }

        return null;
    }

    /**
     * Fresh counter for synthesized dictionary-parameter names on local
     * bindings. Must be unique across the whole compilation unit: two in-scope
     * evidence parameters sharing a name would shadow each other's dictionary.
     */
    public int $nextEvidenceParam = 0;

    /**
     * Pending dictionary obligations, and the solved dictionaries that belong with them, keyed by
     * the node that carries them.
     *
     * These were two public arrays on `Ast\AstNode`. That made "this elaboration is settled" a
     * convention the checker asserted rather than a property of the product: a published tree had a
     * field in which an unresolved obligation could survive into the cache and into a later
     * compilation. They live here instead, in the run that produced them, so a published AST has
     * nowhere to put one, and a node a rewrite copies starts with none because the copy is a new
     * key. A settled site is detached, so the table holds only the sites still outstanding.
     *
     * @var \SplObjectStorage<Ast\AstNode, array{0: list<Ast\PendingConstraint>, 1: list<Ast\PendingConstraint>}>
     */
    public \SplObjectStorage $obligations;

    public function __construct(
        public string $source,
        public string $filename = '',
        public int $fresh = 0,
        string $compileBackend = 'php',
        array $entryModules = [],
    ) {
        $this->compileBackend = $compileBackend;
        $this->entryModules = $entryModules;
        $this->obligations = new \SplObjectStorage();
    }
}
