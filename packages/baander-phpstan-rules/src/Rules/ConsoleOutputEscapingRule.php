<?php

declare(strict_types=1);

namespace Baander\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Accessory\AccessoryNumericStringType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\FloatType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;

/**
 * Stored or external text reaches an operator's terminal only escaped, so it cannot plant a
 * hyperlink, restyle the output or send terminal control sequences.
 *
 * The rule checks calls on Symfony Console's OutputInterface, StyleInterface, Helper\Table and
 * ProgressBar in code under the App namespace outside App\Tests:
 *
 * - A formatter sink, which renders `<tag>` markup, takes only safe values: constant scalars
 *   (which may carry intended markup), integers, floats, booleans, null and numeric strings, the
 *   sanitizer's literal() and literalRows() results, a few producers that cannot emit markup, and
 *   composites of safe parts. Table headers and definition-list titles are labels the code
 *   provides and are not checked.
 * - A block message (success(), error() and the others) is escaped by SymfonyStyle, so it must not
 *   hold literal(), which would print the escaping backslashes; the sanitizer's clean() is the
 *   right call there. A block with `escape: false` is a formatter sink.
 * - Raw output skips the formatter and takes constants, clean(), clip(), JSON that escapes non-ASCII
 *   characters, and composites of these. Plain output runs strip_tags() over the formatted text and
 *   takes constants only.
 * - literal() or literalRows() of a literal() or literalRows() result escapes twice.
 *
 * The rule follows values only through the expression handed to the sink; a variable that holds
 * an escaped string is judged by its type, so escaping belongs at the sink. PHPStan hands rules a
 * pipe into a sink, `$text |> $io->text(...)`, as the call `$io->text($text)`.
 *
 * @implements Rule<CallLike>
 */
final readonly class ConsoleOutputEscapingRule implements Rule
{
    public const string TIP = 'See docs-book/part-2-developer-guide/development/coding-conventions.md#console-output for the house fix.';

    private const array CALLEES = [
        'Symfony\Component\Console\Output\OutputInterface',
        'Symfony\Component\Console\Style\StyleInterface',
        'Symfony\Component\Console\Helper\Table',
        'Symfony\Component\Console\Helper\ProgressBar',
    ];

    /** Formatter sinks: method => the parameters that are printed, as [position, name]. */
    private const array SINKS = [
        'text' => [[0, 'message']],
        'comment' => [[0, 'message']],
        'listing' => [[0, 'elements']],
        'title' => [[0, 'message']],
        'section' => [[0, 'message']],
        'confirm' => [[0, 'question']],
        'ask' => [[0, 'question']],
        'askhidden' => [[0, 'question']],
        'askfile' => [[0, 'question']],
        'choice' => [[0, 'question'], [1, 'choices'], [2, 'default']],
        'tree' => [[0, 'nodes'], [1, 'root']],
        'table' => [[1, 'rows']],
        'horizontaltable' => [[1, 'rows']],
        'setrows' => [[0, 'rows']],
        'addrows' => [[0, 'rows']],
        'addrow' => [[0, 'row']],
        'appendrow' => [[0, 'row']],
        'setrow' => [[1, 'row']],
        'setheadertitle' => [[0, 'title']],
        'setfootertitle' => [[0, 'title']],
        'overwrite' => [[0, 'message']],
        'setmessage' => [[0, 'message']],
    ];

    /** Methods that escape their message; the value is the position of their `escape` parameter, if any. */
    private const array BLOCKS = [
        'success' => null,
        'error' => null,
        'warning' => null,
        'note' => null,
        'info' => null,
        'caution' => null,
        'outlinesuccess' => null,
        'outlineerror' => null,
        'outlinewarning' => null,
        'outlinenote' => null,
        'outlineinfo' => null,
        'outlinecaution' => null,
        'block' => 5,
        'outlineblock' => 4,
    ];

    private const string HELPER = 'Symfony\Component\Console\Helper\Helper';
    private const string TABLE_SEPARATOR = 'Symfony\Component\Console\Helper\TableSeparator';
    private const string TABLE_CELL = 'Symfony\Component\Console\Helper\TableCell';
    private const int OUTPUT_NORMAL = 1;
    private const int OUTPUT_RAW = 2;
    private const int OUTPUT_PLAIN = 4;
    private const int JSON_UNESCAPED_UNICODE = 256;

    /**
     * @param string       $sanitizer     the class with literal(), literalRows(), clean() and clip()
     * @param string       $commandSupport the class whose yesNo() and prettyJson() are safe producers
     * @param list<string> $identifiers   classes whose toString() prints an identifier without markup
     */
    public function __construct(
        private string $sanitizer = 'App\Shared\Interface\Console\TerminalText',
        private string $commandSupport = 'App\Shared\Interface\Console\AdminCommandSupport',
        private array $identifiers = [
            'App\Shared\Domain\Model\PublicId',
            'App\Shared\Domain\Model\Uuid',
            'Symfony\Component\Uid\AbstractUid',
        ],
    ) {
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!self::inApplication($scope)) {
            return [];
        }

        if ($node instanceof StaticCall) {
            return $this->nestedLiteral($node, $scope);
        }

        // PHPStan also hands a null-safe call to rules as a plain method call on the non-null type.
        if (!$node instanceof MethodCall || $node->isFirstClassCallable() || !$node->name instanceof Identifier
            || !self::isConsoleObject($scope->getType($node->var))) {
            return [];
        }

        $method = $node->name->toLowerString();
        $label = $node->name->toString() . '()';

        if (array_key_exists($method, self::BLOCKS)) {
            return $this->block($node, $method, $label, $scope);
        }
        if ($method === 'writeln' || $method === 'write') {
            return $this->write($node, $method, $label, $scope);
        }
        if ($method === 'definitionlist') {
            return $this->definitionList($node, $label, $scope);
        }
        if (!isset(self::SINKS[$method])) {
            return [];
        }

        $errors = [];
        foreach (self::SINKS[$method] as [$position, $name]) {
            $value = self::argument($node, $position, $name);
            if ($value !== null && !$this->isSafe($value, $scope)) {
                $errors[] = $this->unescaped($label, $value);
            }
        }

        return $errors;
    }

    private static function inApplication(Scope $scope): bool
    {
        $namespace = ($scope->getNamespace() ?? '') . '\\';

        return str_starts_with($namespace, 'App\\') && !str_starts_with($namespace, 'App\\Tests\\');
    }

    private static function isConsoleObject(Type $type): bool
    {
        return array_any(self::CALLEES, static fn (string $class): bool => new ObjectType($class)->isSuperTypeOf($type)->yes());
    }

    /** @return list<IdentifierRuleError> */
    private function block(MethodCall $node, string $method, string $label, Scope $scope): array
    {
        $message = self::argument($node, 0, $method === 'block' || $method === 'outlineblock' ? 'messages' : 'message');
        if ($message === null) {
            return [];
        }

        $escapePosition = self::BLOCKS[$method];
        $escape = $escapePosition === null ? null : self::argument($node, $escapePosition, 'escape');
        if ($escape !== null && $scope->getType($escape)->isFalse()->yes()) {
            return $this->isSafe($message, $scope) ? [] : [$this->unescaped($label, $message)];
        }

        return $this->holdsLiteral($message, $scope) ? [$this->error(
            sprintf('The message of %s is escaped by the block; %2$s::literal() in it prints the escaping backslashes. Use %2$s::clean() to drop terminal controls.', $label, $this->short()),
            'baander.consoleOutput.escapedBlock',
            $message,
        )] : [];
    }

    /** @return list<IdentifierRuleError> */
    private function write(MethodCall $node, string $method, string $label, Scope $scope): array
    {
        $messages = self::argument($node, 0, 'messages');
        if ($messages === null) {
            return [];
        }

        $options = $method === 'writeln'
            ? self::argument($node, 1, 'options') ?? self::argument($node, 1, 'type')
            : self::argument($node, 2, 'options') ?? self::argument($node, 2, 'type');

        return match (self::outputType($options, $scope)) {
            self::OUTPUT_RAW => $this->isRawSafe($messages, $scope) ? [] : [$this->error(
                sprintf('Raw output of %s skips the formatter, so it must carry no terminal controls: pass a constant, %2$s::clean(), %2$s::clip() or JSON that escapes non-ASCII characters.', $label, $this->short()),
                'baander.consoleOutput.raw',
                $messages,
            )],
            self::OUTPUT_PLAIN => $scope->getType($messages)->isConstantScalarValue()->yes() ? [] : [$this->error(
                sprintf('Plain output of %s strips tags from the formatted text and cuts stored text at its first "<"; print it in normal output with %s::literal().', $label, $this->short()),
                'baander.consoleOutput.plain',
                $messages,
            )],
            default => $this->isSafe($messages, $scope) ? [] : [$this->unescaped($label, $messages)],
        };
    }

    /**
     * Definition-list titles are labels; every item value is printed through the formatter.
     *
     * @return list<IdentifierRuleError>
     */
    private function definitionList(MethodCall $node, string $label, Scope $scope): array
    {
        $errors = [];
        foreach ($node->getArgs() as $argument) {
            $value = $argument->value;
            $safe = match (true) {
                $argument->unpack => $this->isSafeType($scope->getType($value)->getIterableValueType()),
                $value instanceof Expr\Array_ => array_all($value->items, fn (ArrayItem $item): bool => $this->isSafe($item->value, $scope)),
                default => !$scope->getType($value)->isArray()->yes() || $this->isSafeType($scope->getType($value)),
            };
            if (!$safe) {
                $errors[] = $this->unescaped($label, $value);
            }
        }

        return $errors;
    }

    /** @return list<IdentifierRuleError> */
    private function nestedLiteral(StaticCall $node, Scope $scope): array
    {
        $argument = self::argument($node, 0, 'text') ?? self::argument($node, 0, 'rows');
        if (!$this->isSanitizerCall($node, ['literal', 'literalrows'], $scope) || $argument === null
            || !$this->isLiteralResult($argument, $scope)) {
            return [];
        }

        return [$this->error(
            sprintf('%s::%s() of an escaped value escapes it twice and prints the backslashes.', $this->short(), $node->name instanceof Identifier ? $node->name->toString() : 'literal'),
            'baander.consoleOutput.doubleEscape',
            $node,
        )];
    }

    private static function outputType(?Expr $options, Scope $scope): int
    {
        if ($options === null) {
            return self::OUTPUT_NORMAL;
        }

        $values = $scope->getType($options)->getConstantScalarValues();
        if (count($values) !== 1 || !is_int($values[0])) {
            return self::OUTPUT_NORMAL;
        }

        return ($values[0] & (self::OUTPUT_NORMAL | self::OUTPUT_RAW | self::OUTPUT_PLAIN)) ?: self::OUTPUT_NORMAL;
    }

    /** Whether the formatter prints the value as written, without terminal controls. */
    private function isSafe(Expr $expr, Scope $scope): bool
    {
        if ($this->isSafeType($scope->getType($expr))) {
            return true;
        }

        return match (true) {
            $expr instanceof Pipe => $this->isSafePipe($expr, $scope),
            $expr instanceof StaticCall => $this->isSafeProducer($expr, $scope),
            $expr instanceof MethodCall => !$expr->isFirstClassCallable() && $this->isMarkupFreeMethod($expr, $scope),
            $expr instanceof FuncCall => $this->isSafeFuncCall($expr, $scope),
            $expr instanceof New_ => $this->isSafeNew($expr, $scope),
            $expr instanceof Concat, $expr instanceof Coalesce => $this->isSafe($expr->left, $scope) && $this->isSafe($expr->right, $scope),
            $expr instanceof InterpolatedString => array_all(
                $expr->parts,
                fn (Node $part): bool => $part instanceof InterpolatedStringPart || ($part instanceof Expr && $this->isSafe($part, $scope)),
            ),
            $expr instanceof Ternary => $this->isSafe($expr->if ?? $expr->cond, $scope) && $this->isSafe($expr->else, $scope),
            $expr instanceof Match_ => array_all($expr->arms, fn (Node\MatchArm $arm): bool => $this->isSafe($arm->body, $scope)),
            $expr instanceof Cast\String_ => $this->isSafe($expr->expr, $scope),
            $expr instanceof Expr\Array_ => array_all($expr->items, fn (ArrayItem $item): bool => $this->isSafe($item->value, $scope)),
            default => false,
        };
    }

    /**
     * Constant scalars, which may carry intended markup, and values that cannot carry markup: integers,
     * floats, booleans, null and numeric strings; arrays and table separators of these.
     */
    private function isSafeType(Type $type): bool
    {
        if ($type->isConstantScalarValue()->yes() || self::markupFree()->isSuperTypeOf($type)->yes()
            || new ObjectType(self::TABLE_SEPARATOR)->isSuperTypeOf($type)->yes()) {
            return true;
        }
        if ($type->isArray()->yes()) {
            return $this->isSafeType($type->getIterableValueType());
        }

        $members = TypeUtils::flattenTypes($type);

        return count($members) > 1 && array_all($members, $this->isSafeType(...));
    }

    private static function markupFree(): Type
    {
        return new UnionType([
            new IntegerType(),
            new FloatType(),
            new BooleanType(),
            new NullType(),
            new IntersectionType([new StringType(), new AccessoryNumericStringType()]),
        ]);
    }

    /** A pipe into a first-class callable is the call with the left side as its argument. */
    private function isSafePipe(Pipe $pipe, Scope $scope): bool
    {
        $right = $pipe->right;

        return match (true) {
            $right instanceof StaticCall && $right->isFirstClassCallable() => $this->isSafeProducer($right, $scope),
            $right instanceof MethodCall && $right->isFirstClassCallable() => $this->isMarkupFreeMethod($right, $scope),
            default => false,
        };
    }

    /** literal(), literalRows(), yesNo(), Helper::formatMemory() and Helper::formatTime(), called or as a callable. */
    private function isSafeProducer(StaticCall $call, Scope $scope): bool
    {
        if (!$call->class instanceof Name || !$call->name instanceof Identifier) {
            return false;
        }

        $class = strtolower($scope->resolveName($call->class));
        $method = $call->name->toLowerString();

        return match ($class) {
            strtolower($this->sanitizer) => in_array($method, ['literal', 'literalrows'], true),
            strtolower($this->commandSupport) => $method === 'yesno',
            strtolower(self::HELPER) => in_array($method, ['formatmemory', 'formattime'], true),
            default => false,
        };
    }

    /** DateTimeInterface::format(), an identifier's toString() and an argument-less enum method. */
    private function isMarkupFreeMethod(MethodCall $call, Scope $scope): bool
    {
        if (!$call->name instanceof Identifier) {
            return false;
        }

        $method = $call->name->toLowerString();
        $type = $scope->getType($call->var);
        $arguments = $call->isFirstClassCallable() ? [] : $call->getArgs();

        return ($method === 'format' && new ObjectType('DateTimeInterface')->isSuperTypeOf($type)->yes())
            || ($method === 'tostring' && $arguments === [] && array_any(
                $this->identifiers,
                static fn (string $class): bool => new ObjectType($class)->isSuperTypeOf($type)->yes(),
            ))
            || ($arguments === [] && $type->isEnum()->yes());
    }

    private function isSafeFuncCall(FuncCall $call, Scope $scope): bool
    {
        if (!$call->name instanceof Name || $call->isFirstClassCallable()) {
            return false;
        }

        $arguments = $call->getArgs();
        if (array_any($arguments, static fn (Arg $argument): bool => $argument->unpack)) {
            return false;
        }

        return match ($call->name->toLowerString()) {
            'sprintf' => $arguments !== [] && $scope->getType($arguments[0]->value)->isConstantScalarValue()->yes()
                && array_all(array_slice($arguments, 1), fn (Arg $argument): bool => $this->isSafe($argument->value, $scope)),
            'implode', 'join' => $this->isAcceptedImplode($arguments, $scope, raw: false),
            'array_map' => $arguments !== [] && $this->isAcceptedCallback($arguments[0]->value, $scope, raw: false),
            default => false,
        };
    }

    private function isSafeNew(New_ $new, Scope $scope): bool
    {
        if (!$new->class instanceof Name) {
            return false;
        }

        $class = strtolower($scope->resolveName($new->class));
        $value = $new->getArgs()[0]->value ?? null;

        return $class === strtolower(self::TABLE_SEPARATOR)
            || ($class === strtolower(self::TABLE_CELL) && ($value === null || $this->isSafe($value, $scope)));
    }

    /** Formatter-safe or, with $raw, raw-safe. */
    private function accepts(Expr $expr, Scope $scope, bool $raw): bool
    {
        return $raw ? $this->isRawSafe($expr, $scope) : $this->isSafe($expr, $scope);
    }

    /**
     * implode() with a constant separator over accepted pieces.
     *
     * @param list<Arg> $arguments
     */
    private function isAcceptedImplode(array $arguments, Scope $scope, bool $raw): bool
    {
        return match (count($arguments)) {
            1 => $this->accepts($arguments[0]->value, $scope, $raw),
            2 => $scope->getType($arguments[0]->value)->isConstantScalarValue()->yes() && $this->accepts($arguments[1]->value, $scope, $raw),
            default => false,
        };
    }

    /** An array_map() callback whose every result is accepted. */
    private function isAcceptedCallback(Expr $callback, Scope $scope, bool $raw): bool
    {
        if ($callback instanceof ArrowFunction && $this->accepts($callback->expr, $scope, $raw)) {
            return true;
        }
        if ($callback instanceof Closure) {
            $returns = new NodeFinder()->findInstanceOf($callback->stmts, Return_::class);
            if ($returns !== [] && array_all($returns, fn (Return_ $return): bool => $return->expr !== null && $this->accepts($return->expr, $scope, $raw))) {
                return true;
            }
        }
        if ($callback instanceof StaticCall && $callback->isFirstClassCallable()
            && ($raw ? $this->isRawProducer($callback, $scope) : $this->isSafeProducer($callback, $scope))) {
            return true;
        }
        if (!$raw && $callback instanceof MethodCall && $callback->isFirstClassCallable() && $this->isMarkupFreeMethod($callback, $scope)) {
            return true;
        }

        $type = $scope->getType($callback);

        return $type->isCallable()->yes() && array_all(
            $type->getCallableParametersAcceptors($scope),
            fn (ParametersAcceptor $acceptor): bool => $this->isSafeType($acceptor->getReturnType()),
        );
    }

    /** What raw output may print: no terminal controls, and markup is printed as written anyway. */
    private function isRawSafe(Expr $expr, Scope $scope): bool
    {
        if ($this->isLiteralResult($expr, $scope)) {
            return false;
        }
        if ($this->isSafeType($scope->getType($expr))) {
            return true;
        }

        return match (true) {
            $expr instanceof Pipe => $expr->right instanceof StaticCall && $expr->right->isFirstClassCallable()
                && $this->isRawProducer($expr->right, $scope),
            $expr instanceof StaticCall => $this->isRawProducer($expr, $scope),
            $expr instanceof FuncCall => $this->isRawFuncCall($expr, $scope),
            $expr instanceof Concat => $this->isRawSafe($expr->left, $scope) && $this->isRawSafe($expr->right, $scope),
            $expr instanceof Expr\Array_ => array_all($expr->items, fn (ArrayItem $item): bool => $this->isRawSafe($item->value, $scope)),
            default => false,
        };
    }

    /** clean(), clip() and prettyJson(), called or as a callable. */
    private function isRawProducer(StaticCall $call, Scope $scope): bool
    {
        if (!$call->class instanceof Name || !$call->name instanceof Identifier) {
            return false;
        }

        $class = strtolower($scope->resolveName($call->class));
        $method = $call->name->toLowerString();

        return ($class === strtolower($this->sanitizer) && in_array($method, ['clean', 'clip'], true))
            || ($class === strtolower($this->commandSupport) && $method === 'prettyjson');
    }

    private function isRawFuncCall(FuncCall $call, Scope $scope): bool
    {
        if (!$call->name instanceof Name || $call->isFirstClassCallable()) {
            return false;
        }

        $arguments = $call->getArgs();
        if (array_any($arguments, static fn (Arg $argument): bool => $argument->unpack)) {
            return false;
        }

        return match ($call->name->toLowerString()) {
            'json_encode' => self::escapesUnicode(self::argument($call, 1, 'flags'), $scope),
            'implode', 'join' => $this->isAcceptedImplode($arguments, $scope, raw: true),
            'array_map' => $arguments !== [] && $this->isAcceptedCallback($arguments[0]->value, $scope, raw: true),
            default => false,
        };
    }

    /** Without JSON_UNESCAPED_UNICODE, json_encode() writes every non-ASCII character, C1 controls included, as an escape. */
    private static function escapesUnicode(?Expr $flags, Scope $scope): bool
    {
        if ($flags === null) {
            return true;
        }

        $values = $scope->getType($flags)->getConstantScalarValues();

        return count($values) === 1 && is_int($values[0]) && ($values[0] & self::JSON_UNESCAPED_UNICODE) === 0;
    }

    /** Whether the expression is a literal() or literalRows() result, called or piped. */
    private function isLiteralResult(Expr $expr, Scope $scope): bool
    {
        return ($expr instanceof StaticCall && $this->isSanitizerCall($expr, ['literal', 'literalrows'], $scope))
            || ($expr instanceof Pipe && $expr->right instanceof StaticCall
                && $this->isSanitizerCall($expr->right, ['literal', 'literalrows'], $scope));
    }

    /** Whether literal() or literalRows() appears anywhere in the expression. */
    private function holdsLiteral(Expr $expr, Scope $scope): bool
    {
        return new NodeFinder()->findFirst(
            $expr,
            fn (Node $node): bool => $node instanceof StaticCall && $this->isSanitizerCall($node, ['literal', 'literalrows'], $scope),
        ) !== null;
    }

    /** @param list<string> $methods lower-case method names */
    private function isSanitizerCall(StaticCall $call, array $methods, Scope $scope): bool
    {
        return $call->class instanceof Name && $call->name instanceof Identifier
            && strtolower($scope->resolveName($call->class)) === strtolower($this->sanitizer)
            && in_array($call->name->toLowerString(), $methods, true);
    }

    /** The value given for a parameter, by name or by position; null when the call leaves it out. */
    private static function argument(CallLike $call, int $position, string $name): ?Expr
    {
        if ($call->isFirstClassCallable()) {
            return null;
        }

        $positional = [];
        foreach ($call->getArgs() as $argument) {
            if ($argument->name !== null) {
                if ($argument->name->toString() === $name) {
                    return $argument->value;
                }
                continue;
            }
            $positional[] = $argument->value;
        }

        return $positional[$position] ?? null;
    }

    private function unescaped(string $label, Expr $value): IdentifierRuleError
    {
        return $this->error(
            sprintf('%s prints a value the formatter would read as markup or that may carry terminal controls; pass it through %2$s::literal(), or %2$s::literalRows() for table rows.', $label, $this->short()),
            'baander.consoleOutput.unescaped',
            $value,
        );
    }

    private function error(string $message, string $identifier, Node $node): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)
            ->identifier($identifier)
            ->line($node->getStartLine())
            ->tip(self::TIP)
            ->build();
    }

    private function short(): string
    {
        $position = strrpos($this->sanitizer, '\\');

        return $position === false ? $this->sanitizer : substr($this->sanitizer, $position + 1);
    }
}
