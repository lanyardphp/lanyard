<?php

namespace Lanyard\Laravel\Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bus\Dispatchable as DispatchesJobs;
use Illuminate\Foundation\Events\Dispatchable as DispatchesEvents;
use Illuminate\Support\Facades\Facade;
use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use SplFileInfo;
use Symfony\Component\Finder\Finder;

/**
 * The adapter knows Laravel's own auth and Lanyard, and nothing of a
 * particular app or of another host: no Keyring, no Inertia, no Passport, no
 * App\, and no Fortify or laravel/passkeys outside their hooks (optional
 * peers: each hook alone names its package). And it gets what it uses
 * through the container: no Foundation helper, facade, service location or
 * time off the clock (docs/dependency-injection.md, section 8).
 */
final class ArchitectureTest extends TestCase
{
    private const string FORBIDDEN = '/^\\\\?(Keyring|Inertia|Laravel\\\\(Passport|Fortify|Passkeys)|App)\\\\/';

    private const array FORBIDDEN_PACKAGES = ['keyring/keyring', 'laravel/passport', 'laravel/fortify', 'laravel/passkeys'];

    /** Each optional peer's namespace, and the one file that may name it: its hook. */
    private const array HOOKS = [
        'Laravel\\Fortify\\' => 'src/Hooks/FortifyTwoFactor.php',
        'Laravel\\Passkeys\\' => 'src/Hooks/PasskeyVerified.php',
    ];

    private const array NAMES = [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    /** Strings, where a class name can hide too (app('Keyring\\Keyring')). */
    private const array STRINGS = [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE];

    /** A qualified name anywhere in markup (where a Blade expression can hold one) or a docblock (any tag, a type over several lines). */
    private const string QUALIFIED_NAME = '/(?<![\\w\\\\])\\\\?[A-Za-z_]\\w*(?:\\\\[A-Za-z_]\\w*)+/';

    private const array SCANNED = ['config', 'database', 'src'];

    /** A function called by name: not a method, a declaration or a class. */
    private const array NOT_A_CALL_AFTER = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST];

    /** Laravel's helpers outside Foundation's helpers.php, which locate nothing either way. */
    private const array SUPPORT_HELPERS = ['Illuminate\\Support\\defer', 'Illuminate\\Support\\now'];

    private const array SERVICE_LOCATION = ['Illuminate\\Container\\Container', 'Illuminate\\Contracts\\Container\\*', 'Psr\\Container\\*', 'Illuminate\\Contracts\\Foundation\\Application'];

    private const array TIME_FUNCTIONS = ['time', 'microtime', 'hrtime', 'date_create', 'date_create_immutable', 'date', 'gmdate', 'mktime', 'gmmktime', 'strtotime', 'gettimeofday', 'getdate', 'localtime', 'idate'];

    private const array CARBON = ['Carbon\\Carbon', 'Carbon\\CarbonImmutable', 'Illuminate\\Support\\Carbon'];

    private const array CARBON_NOW = ['now', 'today', 'tomorrow', 'yesterday'];

    /** Carbon's named constructors, which read the time when given none or 'now'. */
    private const array CARBON_PARSE = ['parse', 'make', 'create'];

    /** Where Carbon keeps its default clock: only a provider binds it. */
    private const array CARBON_FACTORIES = ['Carbon\\Factory', 'Carbon\\FactoryImmutable'];

    /** Spot 2's static, by method: where each may be called. Services inject Tables. */
    private const array TABLE_PREFIX_PLACES = [
        'table' => ['database/migrations/*'],
        'useTablePrefix' => [],
    ];

    /** @var list<array{string, string, string}> where, what, and why */
    private const array ALLOWED = [
        ['database/migrations/*', 'Illuminate\\Support\\Facades\\Schema', 'The migrator runs a migration, not the container, so a migration may use facades (spot 3): Schema for the table.'],
    ];

    public function test_nothing_in_the_adapter_references_an_app_or_another_host(): void
    {
        $files = Finder::create()->files()->name('*.php')->in(array_map(fn (string $dir) => self::root()."/{$dir}", self::SCANNED));

        $references = collect($files)->flatMap(fn (SplFileInfo $file) => self::forbiddenReferencesIn((string) $file->getRealPath(), self::relativePath($file)));

        $this->assertSame([], $references->all());
    }

    public function test_a_hook_names_its_own_package_and_no_other(): void
    {
        $fixture = __DIR__.'/Fixtures/Architecture/hook.php.txt';

        $this->assertSame([
            "{$fixture}:7 Laravel\\Passkeys\\Events\\PasskeyVerified",
            "{$fixture}:8 Keyring\\Facades\\Keyring",
            "{$fixture}:10 \\App\\Models\\User",
        ], self::forbiddenReferencesIn($fixture, as: 'src/Hooks/FortifyTwoFactor.php'));
    }

    public function test_every_hook_still_names_its_package(): void
    {
        foreach (self::HOOKS as $namespace => $hook) {
            $named = array_filter(self::forbiddenReferencesIn(self::root()."/{$hook}"), fn (string $reference) => str_contains($reference, " {$namespace}"));

            $this->assertNotEmpty($named, "{$hook} no longer names {$namespace}, so it may no longer name it.");
        }
    }

    public function test_the_adapter_requires_no_other_hosts_package(): void
    {
        $composer = json_decode((string) file_get_contents(self::root().'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        $forbidden = collect((array) $composer['require'])->keys()
            ->filter(fn (string $package) => in_array($package, self::FORBIDDEN_PACKAGES, true) || str_starts_with($package, 'inertiajs/'));

        $this->assertSame([], $forbidden->values()->all());
    }

    public function test_it_catches_a_use_statement_and_a_class_name_in_a_string(): void
    {
        $fixture = __DIR__.'/Fixtures/Architecture/forbidden.php.txt';

        $this->assertSame([
            "{$fixture}:6 Keyring\\Facades\\Keyring",
            "{$fixture}:7 Laravel\\Fortify\\Fortify",
            "{$fixture}:9 Laravel\\Passkeys\\Passkeys",
        ], self::forbiddenReferencesIn($fixture));
    }

    public function test_it_catches_a_namespace_imported_whole_a_group_use_and_a_name_in_markup(): void
    {
        $fixture = __DIR__.'/Fixtures/Architecture/forbidden-namespaces-and-views.php.txt';

        $this->assertSame([
            "{$fixture}:7 Laravel\\Passport",
            "{$fixture}:8 App",
            "{$fixture}:9 Keyring",
            "{$fixture}:13 \\App\\Models\\User",
        ], self::forbiddenReferencesIn($fixture));
    }

    public function test_it_catches_a_name_in_a_docblocks_type(): void
    {
        $fixture = __DIR__.'/Fixtures/Architecture/forbidden-docblocks.php.txt';

        $this->assertSame([
            "{$fixture}:10 \\App\\Models\\User",
            "{$fixture}:11 Keyring\\Facades\\Keyring",
            "{$fixture}:12 \\Inertia\\Response",
            "{$fixture}:14 \\Laravel\\Passport\\Exceptions\\OAuthServerException",
            "{$fixture}:18 \\App\\Models\\User",
            "{$fixture}:21 \\App\\Models\\User",
            "{$fixture}:22 \\Laravel\\Passport\\Client",
            "{$fixture}:24 \\App\\Models\\User",
        ], self::forbiddenReferencesIn($fixture));
    }

    public function test_the_adapter_gets_what_it_uses_through_the_container(): void
    {
        $this->assertSame([], array_values(array_filter(self::lookupsInThePackage(), fn (string $lookup) => self::allowedBy($lookup) === null)));
    }

    public function test_every_allowed_lookup_is_still_there(): void
    {
        $used = array_map(self::allowedBy(...), self::lookupsInThePackage());

        foreach (array_keys(self::ALLOWED) as $entry) {
            $this->assertContains($entry, $used, 'Allowed but no longer used, so no longer allowed: '.implode(' ', self::ALLOWED[$entry]));
        }
    }

    public function test_it_catches_every_kind_of_lookup(): void
    {
        $fixture = 'tests/Fixtures/Architecture/di.php.txt';

        $this->assertSame([
            "{$fixture}:7 Illuminate\\Support\\defer",
            "{$fixture}:8 Illuminate\\Support\\Facades\\Event",
            "{$fixture}:9 Illuminate\\Support\\Facades\\DB",
            "{$fixture}:10 Illuminate\\Support\\Facades",
            "{$fixture}:11 Illuminate\\Container\\Container",
            "{$fixture}:12 Illuminate\\Foundation\\Http\\Kernel",
            "{$fixture}:15 config()",
            "{$fixture}:16 now()",
            "{$fixture}:17 Illuminate\\Support\\Facades\\Cache",
            "{$fixture}:18 Facades\\Lanyard\\Secrets",
            "{$fixture}:19 \\DB",
            "{$fixture}:20 resolve()",
            "{$fixture}:22 \$this->app",
            "{$fixture}:23 Illuminate\\Support\\Facades\\Event",
            "{$fixture}:24 time()",
            "{$fixture}:25 new DateTimeImmutable()",
            "{$fixture}:26 Carbon\\CarbonImmutable::now",
            "{$fixture}:27 Lanyard\\Lanyard::table",
            "{$fixture}:28 Lanyard\\Laravel\\Tests\\Fixtures\\PackageFacade",
            "{$fixture}:29 Illuminate\\Queue\\CallQueuedClosure::dispatch",
            "{$fixture}:30 date()",
            "{$fixture}:31 strtotime()",
            "{$fixture}:32 new Carbon\\CarbonImmutable()",
            "{$fixture}:33 Carbon\\CarbonImmutable::parse",
            "{$fixture}:35 Carbon\\FactoryImmutable",
        ], self::lookupsIn(self::root()."/{$fixture}", $fixture));
    }

    public function test_a_migration_keeps_schema_and_nothing_else(): void
    {
        $fixture = self::root().'/tests/Fixtures/Architecture/di-migration.php.txt';
        $as = 'database/migrations/2026_01_01_000000_di.php';

        $lookups = self::lookupsIn($fixture, $as);

        $this->assertSame([
            "{$as}:4 Illuminate\\Support\\Facades\\DB",
            "{$as}:5 Illuminate\\Support\\Facades\\Schema",
        ], $lookups);
        $this->assertSame(["{$as}:4 Illuminate\\Support\\Facades\\DB"], array_values(array_filter($lookups, fn (string $lookup) => self::allowedBy($lookup) === null)));
    }

    public function test_no_public_signature_names_an_internal_class(): void
    {
        $this->assertSame([], self::internalClassesInPublicSignatures(self::classesIn('Lanyard\\Laravel\\')));
    }

    /**
     * Each forbidden name or string, as "file:line name". Read as the file at
     * $as (relative to the package root), an optional peer's hook may name
     * that peer.
     *
     * @return list<string>
     */
    private static function forbiddenReferencesIn(string $path, ?string $as = null): array
    {
        $tokens = PhpToken::tokenize((string) file_get_contents($path));

        return array_values(collect($tokens)
            ->flatMap(fn (PhpToken $token, int $index) => self::referencesIn($token, $tokens[$index + 1] ?? null))
            ->filter(fn (array $reference) => preg_match(self::FORBIDDEN, $reference[1]) === 1)
            ->reject(fn (array $reference) => $as !== null && self::hookFor($reference[1]) === $as)
            ->map(fn (array $reference) => "{$path}:{$reference[0]} ".rtrim($reference[1], '\\'))
            ->all());
    }

    /** The hook that may name this, if it's an optional peer's. */
    private static function hookFor(string $name): ?string
    {
        $peer = array_find(array_keys(self::HOOKS), fn (string $namespace) => str_starts_with(ltrim($name, '\\'), $namespace));

        return $peer === null ? null : self::HOOKS[$peer];
    }

    private static function relativePath(SplFileInfo $file): string
    {
        return substr((string) $file->getRealPath(), strlen(self::root()) + 1);
    }

    /**
     * The names and strings a token holds, with their lines, and every name
     * in a docblock. A name reads as the namespace it opens, so
     * Laravel\Passport imported whole counts, and so does the word before the
     * separator of a group use (Keyring\{…}).
     *
     * @return list<array{int, string}>
     */
    private static function referencesIn(PhpToken $token, ?PhpToken $next): array
    {
        if ($token->is(T_INLINE_HTML)) {
            return self::namesIn($token->text, $token->line);
        }

        if ($token->is(T_DOC_COMMENT)) {
            return self::namesIn($token->text, $token->line);
        }

        if ($token->is(self::STRINGS)) {
            return [[$token->line, str_replace('\\\\', '\\', trim($token->text, '\'"'))]];
        }

        if ($token->is(self::NAMES) || ($token->is(T_STRING) && $next?->is(T_NS_SEPARATOR))) {
            return [[$token->line, "{$token->text}\\"]];
        }

        return [];
    }

    /** @return list<array{int, string}> each qualified name in the text, with its line */
    private static function namesIn(string $text, int $line): array
    {
        preg_match_all(self::QUALIFIED_NAME, $text, $names, PREG_OFFSET_CAPTURE);

        return array_map(fn (array $name) => [$line + substr_count($text, "\n", 0, $name[1]), "{$name[0]}\\"], $names[0]);
    }

    /** @return list<string> every lookup in the package's shipped code, as "path:line what" */
    private static function lookupsInThePackage(): array
    {
        $files = Finder::create()->files()->name('*.php')->in(array_map(fn (string $dir) => self::root()."/{$dir}", self::SCANNED))->sortByName();

        return array_values(collect($files)
            ->flatMap(fn (SplFileInfo $file) => self::lookupsIn((string) $file->getRealPath(), substr((string) $file->getRealPath(), strlen(self::root()) + 1)))
            ->all());
    }

    /** The ALLOWED entry that lets this lookup through, or null. */
    private static function allowedBy(string $lookup): ?int
    {
        [$where, $what] = explode(' ', $lookup, 2);
        $path = substr($where, 0, (int) strrpos($where, ':'));

        foreach (self::ALLOWED as $entry => [$allowedWhere, $allowedWhat]) {
            if (fnmatch($allowedWhere, $path, FNM_NOESCAPE) && fnmatch($allowedWhat, $what, FNM_NOESCAPE)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Every Foundation helper called, facade named (any Facade subclass),
     * service looked up, clock read past the injected one, event or job
     * dispatched through Foundation's Dispatchable, and spot 2 used out of
     * its place, as "path:line what". Names resolve through the file's
     * namespace and imports.
     *
     * @param  string  $as  the path relative to the package root, which some rules depend on
     * @return list<string>
     */
    private static function lookupsIn(string $file, string $as): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($file)), fn (PhpToken $token) => ! $token->isIgnorable()));
        $inProvider = str_ends_with($as, 'ServiceProvider.php');
        $namespace = '';
        $classes = [];
        $functions = [];
        $depth = 0;
        $lookups = [];

        for ($i = 0; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            $previous = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;

            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            } elseif ($token->is(T_NAMESPACE) && $next?->is([T_STRING, T_NAME_QUALIFIED])) {
                $namespace = $next->text;
                $i++;
            } elseif ($token->is(T_USE) && $depth === 0) {
                foreach (self::imports($tokens, $i) as [$line, $kind, $alias, $name]) {
                    if ($kind === 'function') {
                        $functions[strtolower($alias)] = $name;
                        $lookups[] = [$line, self::forbiddenName($name, $inProvider) ?? self::forbiddenFunction($name)];
                    } else {
                        $classes[$alias] = $name;
                        $lookups[] = [$line, self::forbiddenName($name, $inProvider)];
                    }
                }
            } elseif ($token->is(T_VARIABLE) && $token->text === '$this' && $next?->is(T_OBJECT_OPERATOR) && ($tokens[$i + 2] ?? null)?->text === 'app' && ($tokens[$i + 3] ?? null)?->text !== '(') {
                $lookups[] = [$token->line, $inProvider ? null : '$this->app'];
            } elseif ($token->is(self::STRINGS) && preg_match('/^\\\\?[A-Za-z_]\\w*(\\\\[A-Za-z_]\\w*)+$/', $name = str_replace('\\\\', '\\', trim($token->text, '\'"'))) === 1) {
                $lookups[] = [$token->line, self::forbiddenName(ltrim($name, '\\'), $inProvider)];
            } elseif ($token->is(T_NEW) && $next?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $lookups[] = [$token->line, self::newDateWithoutArguments(self::resolve($next, $namespace, $classes), array_slice($tokens, $i + 2, 3))];
            } elseif ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && $next?->text === '(' && ! $previous?->is(self::NOT_A_CALL_AFTER)) {
                $function = $functions[strtolower(ltrim($token->text, '\\'))] ?? ltrim($token->text, '\\');
                $lookups[] = [$token->line, self::forbiddenName($function, $inProvider) ?? self::forbiddenFunction($function)];
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $name = self::resolve($token, $namespace, $classes);
                $member = $next?->is(T_DOUBLE_COLON) ? ($tokens[$i + 2] ?? null)?->text : null;
                $imported = $token->is(T_STRING) && isset($classes[$token->text]);
                $lookups[] = [$token->line, ($imported ? null : self::globalAlias($token, $namespace, $next) ?? self::forbiddenName($name, $inProvider))
                    ?? self::clockRead($name, $member, array_slice($tokens, $i + 3, 3))
                    ?? self::dispatchedThroughFoundation($name, $member)
                    ?? self::tablePrefixOutOfPlace($name, $member, $as)];
            }
        }

        return array_values(array_map(
            fn (array $lookup) => "{$as}:{$lookup[0]} {$lookup[1]}",
            array_filter($lookups, fn (array $lookup) => $lookup[1] !== null),
        ));
    }

    /**
     * The imports of the use statement at $i, which it moves past: each with
     * its line, kind (class or function), alias and full name.
     *
     * @param  list<PhpToken>  $tokens
     * @return list<array{int, string, string, string}>
     */
    private static function imports(array $tokens, int &$i): array
    {
        if (($tokens[$i - 1] ?? null)?->text === ')') {
            return [];
        }

        $imports = [];
        $kind = 'class';
        $prefix = '';

        for ($i++; $i < count($tokens) && $tokens[$i]->text !== ';'; $i++) {
            $token = $tokens[$i];

            if ($token->is(T_FUNCTION)) {
                $kind = 'function';
            } elseif ($token->is(T_NS_SEPARATOR) && ($tokens[$i + 1] ?? null)?->text === '{') {
                $prefix = ltrim($tokens[$i - 1]->text, '\\').'\\';
                array_pop($imports);
            } elseif ($token->text === '}') {
                $prefix = '';
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && ! ($tokens[$i - 1] ?? null)?->is(T_AS)) {
                $name = $prefix.ltrim($token->text, '\\');
                $as = ($tokens[$i + 1] ?? null)?->is(T_AS) ? $tokens[$i + 2]->text : substr((string) strrchr('\\'.$name, '\\'), 1);
                $imports[] = [$token->line, $kind, $as, $name];
            }
        }

        return $imports;
    }

    /** @param  array<string, string>  $classes  imports by alias */
    private static function resolve(PhpToken $token, string $namespace, array $classes): string
    {
        if ($token->is(T_NAME_FULLY_QUALIFIED)) {
            return ltrim($token->text, '\\');
        }

        [$first, $rest] = array_pad(explode('\\', $token->text, 2), 2, null);

        if (isset($classes[$first])) {
            return $classes[$first].($rest === null ? '' : "\\{$rest}");
        }

        return ltrim("{$namespace}\\{$token->text}", '\\');
    }

    /** Real-time facades are matched by prefix before any class is loaded: loading one writes it to the app's cache. */
    private static function forbiddenName(string $name, bool $inProvider): ?string
    {
        $forbidden = str_starts_with("{$name}\\", 'Illuminate\\Support\\Facades\\')
            || str_starts_with($name, 'Facades\\')
            || str_starts_with($name, 'Illuminate\\Foundation\\')
            || in_array($name, self::SUPPORT_HELPERS, true)
            || (! $inProvider && array_filter(self::SERVICE_LOCATION, fn (string $pattern) => fnmatch($pattern, $name, FNM_NOESCAPE)) !== [])
            || (! $inProvider && in_array($name, self::CARBON_FACTORIES, true))
            || is_subclass_of($name, Facade::class);

        return $forbidden ? $name : null;
    }

    private static function forbiddenFunction(string $function): ?string
    {
        $name = strtolower($function);

        return in_array($name, self::foundationHelpers(), true) || in_array($name, self::TIME_FUNCTIONS, true) ? "{$name}()" : null;
    }

    /** A facade's global alias (\DB, or DB where there's no namespace), not one of Str's or Arr's kind. */
    private static function globalAlias(PhpToken $token, string $namespace, ?PhpToken $next): ?string
    {
        $global = $token->is(T_NAME_FULLY_QUALIFIED) || ($namespace === '' && $token->is(T_STRING) && $next?->is(T_DOUBLE_COLON));
        $alias = ltrim($token->text, '\\');

        return $global && in_array($alias, self::facadeAliases(), true) ? "\\{$alias}" : null;
    }

    /** @param  list<PhpToken>  $after  the tokens after the member */
    private static function clockRead(string $class, ?string $member, array $after): ?string
    {
        if (! in_array($class, self::CARBON, true)) {
            return null;
        }

        $method = strtolower((string) $member);
        $parsesNow = in_array($method, self::CARBON_PARSE, true) && ($after[0] ?? null)?->text === '(' && self::givesNoTime($after);

        return in_array($method, self::CARBON_NOW, true) || $parsesNow ? "{$class}::{$member}" : null;
    }

    /** CallQueuedClosure::dispatch() and its kind, which hand the job or event to the bus's helper or event(). */
    private static function dispatchedThroughFoundation(string $class, ?string $member): ?string
    {
        if (! preg_match('/^(dispatch\\w*|broadcast)$/i', (string) $member) || ! class_exists($class)) {
            return null;
        }

        $traits = class_uses_recursive($class);

        return isset($traits[DispatchesEvents::class]) || isset($traits[DispatchesJobs::class]) ? "{$class}::{$member}" : null;
    }

    /** @param  list<PhpToken>  $after  the tokens after the class name */
    private static function newDateWithoutArguments(string $class, array $after): ?string
    {
        if (! in_array($class, ['DateTime', 'DateTimeImmutable', ...self::CARBON], true)) {
            return null;
        }

        return self::givesNoTime($after) ? "new {$class}()" : null;
    }

    /**
     * Whether the arguments these tokens open give no time, so the current
     * one is read: none at all, (), or ('now').
     *
     * @param  list<PhpToken>  $after
     */
    private static function givesNoTime(array $after): bool
    {
        $arguments = implode('', array_map(fn (PhpToken $token) => $token->text, $after));

        return ($after[0] ?? null)?->text !== '(' || str_starts_with($arguments, '()') || preg_match('/^\\([\'"]now[\'"]\\)/i', $arguments) === 1;
    }

    private static function tablePrefixOutOfPlace(string $class, ?string $method, string $as): ?string
    {
        $places = $class === 'Lanyard\\Lanyard' ? self::TABLE_PREFIX_PLACES[(string) $method] ?? null : null;

        if ($places === null || array_filter($places, fn (string $place) => fnmatch($place, $as, FNM_NOESCAPE)) !== []) {
            return null;
        }

        return "{$class}::{$method}";
    }

    /** @return list<string> the functions Foundation's helpers.php defines, read from the installed framework */
    private static function foundationHelpers(): array
    {
        static $helpers = null;

        if ($helpers === null) {
            preg_match_all("/function_exists\\('(\\w+)'\\)/", (string) file_get_contents(dirname((string) (new ReflectionClass(Application::class))->getFileName()).'/helpers.php'), $matches);
            $helpers = array_map(strtolower(...), $matches[1]);
        }

        return $helpers;
    }

    /** @return list<string> the global aliases that point at a facade */
    private static function facadeAliases(): array
    {
        return array_keys(array_filter(Facade::defaultAliases()->all(), fn (string $class) => str_starts_with($class, 'Illuminate\\Support\\Facades\\')));
    }

    /**
     * Each public method (the constructor too) and property of each class
     * that isn't internal, and each parent or interface of one, that names an
     * internal class: in its declared types, or in the types its docblock's
     * param, return, throws or var tags give. A member marked internal is let
     * through: a constructor only the container calls, say. Each package's
     * ArchitectureTest has this check: change them together.
     *
     * @param  list<class-string>  $classes
     * @return list<string> as "Class::member() names Internal"
     */
    private static function internalClassesInPublicSignatures(array $classes): array
    {
        $found = [];

        foreach (array_map(fn (string $class) => new ReflectionClass($class), $classes) as $class) {
            if (self::isInternal($class->getDocComment())) {
                continue;
            }

            $named = [$class->name => [...($class->getParentClass() === false ? [] : [$class->getParentClass()->name]), ...$class->getInterfaceNames()]];

            foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->class === $class->name && ! self::isInternal($method->getDocComment())) {
                    $named["{$class->name}::{$method->name}()"] = [
                        ...self::declaredClasses($method->getReturnType()),
                        ...array_merge([], ...array_map(fn (ReflectionParameter $parameter) => self::declaredClasses($parameter->getType()), $method->getParameters())),
                        ...self::docblockClasses($method->getDocComment(), 'param|return|throws', (string) $method->getFileName()),
                    ];
                }
            }

            foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->class === $class->name && ! self::isInternal($property->getDocComment())) {
                    $named["{$class->name}::\${$property->name}"] = [...self::declaredClasses($property->getType()), ...self::docblockClasses($property->getDocComment(), 'var', (string) $class->getFileName())];
                }
            }

            foreach ($named as $member => $names) {
                foreach (array_unique($names) as $name) {
                    if ((class_exists($name) || interface_exists($name) || trait_exists($name)) && self::isInternal((new ReflectionClass($name))->getDocComment())) {
                        $found[] = "{$member} names {$name}";
                    }
                }
            }
        }

        return $found;
    }

    /** Whether the docblock has an @internal tag of its own (at a line's start). */
    private static function isInternal(string|false $docblock): bool
    {
        return $docblock !== false && preg_match('/^\s*(?:\/\*\*|\*)\s*@internal\b/m', $docblock) === 1;
    }

    /** @return list<string> the classes a declared type names */
    private static function declaredClasses(?ReflectionType $type): array
    {
        return match (true) {
            $type instanceof ReflectionNamedType => $type->isBuiltin() ? [] : [$type->getName()],
            $type instanceof ReflectionUnionType, $type instanceof ReflectionIntersectionType => array_merge([], ...array_map(self::declaredClasses(...), $type->getTypes())),
            default => [],
        };
    }

    /**
     * The classes the type after each of these tags names (generics, shapes
     * and unions included, never a shape's key, optional or not, or the
     * description), resolved as PHP resolves a name in the file it's written
     * in.
     *
     * @return list<string>
     */
    private static function docblockClasses(string|false $docblock, string $tags, string $file): array
    {
        if ($docblock === false) {
            return [];
        }

        $text = (string) preg_replace('/^\s*\/?\*+\/?[ \t]?/m', '', $docblock);
        preg_match_all('/@(?:'.$tags.')\s+((?:[^\s<({\[]+|(?<group>[<({\[](?:[^<>(){}\[\]]++|(?&group))*[>)}\]])|\s*[|&]\s*)+)/', $text, $types);
        preg_match_all('/(?<![\w\\\\-])\\\\?[A-Za-z_][\w\\\\]*+(?!\??\s*:(?!:))/', (string) preg_replace('/\'[^\']*\'|"[^"]*"/', '', implode(' ', $types[1])), $names);

        $tokens = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($file)), fn (PhpToken $token) => ! $token->isIgnorable()));
        $namespace = '';
        $imports = [];

        for ($i = 0; $i < count($tokens) && ! $tokens[$i]->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]); $i++) {
            if ($tokens[$i]->is(T_NAMESPACE)) {
                $namespace = $tokens[$i + 1]->text;
            } elseif ($tokens[$i]->is(T_USE)) {
                foreach (self::imports($tokens, $i) as [, $kind, $alias, $name]) {
                    $imports += $kind === 'class' ? [$alias => $name] : [];
                }
            }
        }

        return array_map(fn (string $name) => self::resolve(new PhpToken(match (true) {
            str_starts_with($name, '\\') => T_NAME_FULLY_QUALIFIED,
            str_contains($name, '\\') => T_NAME_QUALIFIED,
            default => T_STRING,
        }, $name), $namespace, $imports), $names[0]);
    }

    /** @return list<class-string> each class, interface, trait and enum in src/, named by its path under the package's namespace */
    private static function classesIn(string $namespace): array
    {
        $src = self::root().'/src/';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS));
        $classes = collect(iterator_to_array($files, false))
            ->filter(fn (SplFileInfo $file) => $file->getExtension() === 'php')
            ->map(fn (SplFileInfo $file) => $namespace.strtr(substr($file->getPathname(), strlen($src), -4), '/', '\\'))
            ->sort()
            ->values()
            ->all();

        /** @var list<class-string> $classes */
        return $classes;
    }

    private static function root(): string
    {
        return dirname(__DIR__);
    }
}
