<?php

declare(strict_types=1);

namespace Quire\Extend;

use Quire\Schema\SchemaKindInterface;

/**
 * Adds a kind of document people make in the admin, next to core's content types:
 *
 *     new Extend\SchemaKinds()
 *         ->kind(Forms\FormKind::class),
 *
 * The kind checks its documents' own parts and turns each into the extenders code would use (see
 * {@see SchemaKindInterface}). While the extension is disabled, its documents are left out of the build and
 * reported to those who may change the schema; their data is kept.
 *
 * @experimental until the form builder has shipped once
 */
final class SchemaKinds implements ExtenderInterface
{
    /** @internal Parameter: array<string, array{class: class-string<SchemaKindInterface>, owner: string}>, by kind name */
    public const string PARAMETER = 'quire.schema.kinds';

    private const string NAME_PATTERN = '/^[a-z][a-z0-9-]{0,31}$/';

    /** @var list<class-string<SchemaKindInterface>> */
    private array $kinds = [];

    /**
     * @param class-string<SchemaKindInterface> $class A class Quire creates with `new`, without arguments
     */
    public function kind(string $class): self
    {
        $this->kinds[] = $class;

        return $this;
    }

    public function extend(ExtenderContext $context): void
    {
        /** @var array<string, array{class: class-string<SchemaKindInterface>, owner: string}> $registered */
        $registered = $context->container()->getParameterBag()->all()[self::PARAMETER] ?? [];

        foreach ($this->kinds as $class) {
            $where = \sprintf('Extend\SchemaKinds::kind(%s::class)', $class);

            if (!class_exists($class) || !is_subclass_of($class, SchemaKindInterface::class)) {
                throw $context->error($where, \sprintf('Schema kinds are classes implementing %s.', SchemaKindInterface::class));
            }

            $reflection = new \ReflectionClass($class);

            if (!$reflection->isInstantiable() || 0 !== ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0)) {
                throw $context->error($where, 'Quire creates schema kinds with `new`, without arguments: the class can\'t have required constructor arguments.');
            }

            $name = new $class()->name();

            if (1 !== preg_match(self::NAME_PATTERN, $name)) {
                throw $context->error($where, \sprintf('The kind\'s name "%s" starts with a lowercase letter, then up to 31 lowercase letters, digits or hyphens.', $name));
            }

            if (isset($registered[$name])) {
                throw $context->error($where, \sprintf('The kind "%s" is already registered by "%s".', $name, $registered[$name]['owner']));
            }

            $registered[$name] = ['class' => $class, 'owner' => $context->id];
        }

        $context->container()->setParameter(self::PARAMETER, $registered);
    }

    /**
     * The registered kinds, by name, from the parameter.
     *
     * @internal
     *
     * @return array<string, SchemaKindInterface>
     */
    public static function instances(mixed $registered): array
    {
        $kinds = [];

        foreach (\is_array($registered) ? $registered : [] as $name => $entry) {
            $class = \is_array($entry) ? ($entry['class'] ?? null) : null;

            if (\is_string($name) && \is_string($class) && is_subclass_of($class, SchemaKindInterface::class)) {
                $kinds[$name] = new $class();
            }
        }

        return $kinds;
    }
}
