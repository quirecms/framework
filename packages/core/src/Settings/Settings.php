<?php

declare(strict_types=1);

namespace Quire\Settings;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Quire\Clock\Instant;
use Quire\Settings\Event\SettingChanged;
use Quire\Settings\Exception\InvalidSettingValueException;
use Quire\Settings\Exception\UnknownSettingException;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Reads and changes site settings.
 *
 * A setting's value comes from, in order of precedence:
 * 1. an environment variable (see {@see SettingDefinition::environmentVariable()}), which can't be changed here;
 * 2. the value stored in the database;
 * 3. the default it was declared with.
 *
 * @api
 */
final class Settings implements ResetInterface
{
    /** @var array<string, mixed>|null Stored values, loaded once per request */
    private ?array $stored = null;

    /**
     * @param array<string, mixed>|null           $environment Environment variables; null reads the real environment
     * @param iterable<SettingValidatorInterface> $validators
     */
    public function __construct(
        private readonly SettingsSchema $schema,
        private readonly Connection $connection,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly ClockInterface $clock,
        private readonly ?array $environment = null,
        #[AutowireIterator(SettingValidatorInterface::TAG)]
        private readonly iterable $validators = [],
    ) {
    }

    /**
     * @throws UnknownSettingException
     */
    public function get(string $key): mixed
    {
        $definition = $this->schema->get($key);
        $override = $this->environmentValue($definition);

        if (null !== $override) {
            return $override[0];
        }

        $stored = $this->stored();

        if (\array_key_exists($key, $stored) && null === $definition->validate($stored[$key])) {
            return $stored[$key];
        }

        // Missing, or stored before the declaration changed: fall back to the default.
        return $definition->default;
    }

    public function getString(string $key): string
    {
        $value = $this->get($key);

        return \is_string($value) ? $value : throw $this->wrongType($key, 'string');
    }

    public function getBool(string $key): bool
    {
        $value = $this->get($key);

        return \is_bool($value) ? $value : throw $this->wrongType($key, 'bool');
    }

    public function getInt(string $key): int
    {
        $value = $this->get($key);

        return \is_int($value) ? $value : throw $this->wrongType($key, 'int');
    }

    public function getFloat(string $key): float
    {
        $value = $this->get($key);

        return \is_float($value) || \is_int($value) ? (float) $value : throw $this->wrongType($key, 'float');
    }

    /**
     * @return list<string>
     */
    public function getList(string $key): array
    {
        $value = $this->get($key);

        if (!\is_array($value) || !array_is_list($value)) {
            throw $this->wrongType($key, 'list');
        }

        $list = [];

        foreach ($value as $item) {
            $list[] = \is_string($item) ? $item : throw $this->wrongType($key, 'list');
        }

        return $list;
    }

    /**
     * Where a setting's current value comes from: "environment", "database" or "default".
     */
    public function source(string $key): string
    {
        $definition = $this->schema->get($key);

        return match (true) {
            null !== $this->environmentValue($definition) => 'environment',
            \array_key_exists($key, $this->stored()) && null === $definition->validate($this->stored()[$key]) => 'database',
            default => 'default',
        };
    }

    /**
     * Who keeps the setting from being changed here: "server" when an environment variable sets it, or null.
     *
     * @throws UnknownSettingException
     */
    public function lockedBy(string $key): ?string
    {
        return null === $this->environmentValue($this->schema->get($key)) ? null : 'server';
    }

    /**
     * Why {@see set()} would refuse the value, or null when it wouldn't: for a preview, as nothing is changed.
     *
     * @throws UnknownSettingException
     */
    public function problem(string $key, mixed $value): ?string
    {
        $definition = $this->schema->get($key);

        return null === $this->lockedBy($key) ? $this->refusal($definition, $value) : $this->locked($definition);
    }

    /**
     * Whether the setting says something as the site is set up now: e.g. the homepage's page only when the homepage
     * shows one (see {@see SettingDefinition::$onlyWhen}). Its value is kept, and returned, all the same.
     *
     * @throws UnknownSettingException
     */
    public function applies(string $key): bool
    {
        return array_all($this->schema->get($key)->onlyWhen, fn (?array $values, string $other): bool => null === $values ? !\in_array($this->get($other), [null, '', []], true) : \in_array($this->get($other), $values, true));
    }

    /**
     * Current values of every declared setting, or only those whose key starts with $prefix.
     *
     * @return array<string, mixed>
     */
    public function all(string $prefix = ''): array
    {
        $values = [];

        foreach (array_keys($this->schema->all($prefix)) as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    /**
     * @throws UnknownSettingException
     * @throws InvalidSettingValueException when the value doesn't fit, or an environment variable overrides the setting
     */
    public function set(string $key, mixed $value): void
    {
        $definition = $this->schema->get($key);
        $this->assertNotOverridden($definition);

        $refusal = $this->refusal($definition, $value);

        if (null !== $refusal) {
            throw new InvalidSettingValueException(\sprintf('Invalid value for setting "%s": %s', $key, $refusal));
        }

        $old = $this->get($key);

        $this->connection->executeStatement(
            'INSERT INTO quire.setting (name, value, updated_at) VALUES (:name, :value, :now)
             ON CONFLICT (name) DO UPDATE SET value = EXCLUDED.value, updated_at = EXCLUDED.updated_at',
            ['name' => $key, 'value' => json_encode($value, \JSON_THROW_ON_ERROR), 'now' => $this->clock->now()->format(Instant::SQL)],
        );
        $this->stored = null;

        if ($old !== $value) {
            $this->dispatcher->dispatch(new SettingChanged($key, $old, $value));
        }
    }

    /**
     * Removes the stored value, so the setting falls back to its default.
     *
     * @throws UnknownSettingException
     * @throws InvalidSettingValueException when an environment variable overrides the setting
     */
    public function restoreDefault(string $key): void
    {
        $definition = $this->schema->get($key);
        $this->assertNotOverridden($definition);

        $old = $this->get($key);
        $this->connection->executeStatement('DELETE FROM quire.setting WHERE name = :name', ['name' => $key]);
        $this->stored = null;

        if ($old !== $definition->default) {
            $this->dispatcher->dispatch(new SettingChanged($key, $old, $definition->default));
        }
    }

    /**
     * Removes a setting's stored value, whether anything declares it now or not: e.g. one of a disabled
     * extension's, which is kept until it's enabled again. A declared one falls back to its default.
     *
     * @return bool Whether there was a stored value
     *
     * @throws InvalidSettingValueException when an environment variable overrides the setting
     */
    public function forget(string $key): bool
    {
        $definition = $this->schema->has($key) ? $this->schema->get($key) : null;

        if ($definition instanceof SettingDefinition) {
            $this->assertNotOverridden($definition);
        }

        $old = $definition instanceof SettingDefinition ? $this->get($key) : null;
        $removed = $this->connection->executeStatement('DELETE FROM quire.setting WHERE name = :name', ['name' => $key]) > 0;
        $this->stored = null;

        if ($definition instanceof SettingDefinition && $removed && $old !== $definition->default) {
            $this->dispatcher->dispatch(new SettingChanged($key, $old, $definition->default));
        }

        return $removed;
    }

    /**
     * Forgets the values loaded for this request, so long-running workers see changes made elsewhere.
     */
    public function reset(): void
    {
        $this->stored = null;
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        if (null !== $this->stored) {
            return $this->stored;
        }

        $stored = [];

        foreach ($this->connection->fetchAllKeyValue('SELECT name, value FROM quire.setting') as $name => $json) {
            $stored[(string) $name] = \is_string($json) ? json_decode($json, true, flags: \JSON_THROW_ON_ERROR) : null;
        }

        return $this->stored = $stored;
    }

    /**
     * @return array{mixed}|null The overriding value (wrapped, since it may be null), or null when not overridden
     */
    private function environmentValue(SettingDefinition $definition): ?array
    {
        $name = $definition->environmentVariable();
        $text = null !== $this->environment
            ? $this->environment[$name] ?? null
            : $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        if (!\is_string($text)) {
            return null;
        }

        try {
            return [$definition->type->parse($text, $definition->choices)];
        } catch (\InvalidArgumentException $e) {
            throw new InvalidSettingValueException(\sprintf('The environment variable %s, which overrides setting "%s", is invalid: %s', $name, $definition->key, $e->getMessage()), $e->getCode(), previous: $e);
        }
    }

    private function assertNotOverridden(SettingDefinition $definition): void
    {
        if (null !== $this->environmentValue($definition)) {
            throw new InvalidSettingValueException($this->locked($definition));
        }
    }

    private function locked(SettingDefinition $definition): string
    {
        return \sprintf('The setting "%s" is set by the environment variable %s, so it can\'t be changed here. Change or remove the environment variable instead.', $definition->key, $definition->environmentVariable());
    }

    /**
     * What the setting declares, then what the validators say.
     */
    private function refusal(SettingDefinition $definition, mixed $value): ?string
    {
        $refusal = $definition->refusal($value);

        foreach ($this->validators as $validator) {
            $refusal ??= $validator->validate($definition->key, $value, $this);
        }

        return $refusal;
    }

    private function wrongType(string $key, string $expected): \LogicException
    {
        return new \LogicException(\sprintf('The setting "%s" is a %s setting, so it has no %s value. Use get(), or the getter matching its type.', $key, $this->schema->get($key)->type->value, $expected));
    }
}
