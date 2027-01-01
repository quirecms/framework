<?php

declare(strict_types=1);

namespace Quire\Extension;

use Psr\EventDispatcher\EventDispatcherInterface;
use Quire\Extend\ContentType;
use Quire\Extend\ExtenderContext;
use Quire\Extension\Event\ExtensionDisabled;
use Quire\Extension\Event\ExtensionEnabled;
use Quire\Extension\Exception\DependencyException;
use Quire\Extension\Exception\DependencyProblem;
use Quire\Extension\Exception\ExtensionRequiredBySiteException;
use Quire\Extension\Exception\ExtensionStateException;
use Quire\Extension\Exception\UnknownExtensionException;
use Quire\Extension\State\ExtensionStateStoreInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Enables and disables extensions, and reports which ones run.
 *
 * @api
 */
final readonly class ExtensionManager
{
    public function __construct(
        private InstalledExtensions $installed,
        private ExtensionStateStoreInterface $state,
        private EventDispatcherInterface $dispatcher,
        private DependencyResolver $resolver = new DependencyResolver(),
        /** @var list<array{owner: string, by: string, type: string, contentType: string, field: string}> */
        #[Autowire(param: ContentType::FIELD_TYPE_USES_PARAMETER)]
        private array $fieldTypeUses = [],
        /** @var list<string> */
        #[Autowire(param: SiteRequirements::PARAMETER)]
        private array $requiredBySite = [],
    ) {
    }

    /**
     * The extensions the site requires ("extra.quire.requires" in its composer.json): always enabled,
     * and never disabled.
     *
     * @return list<string>
     */
    public function requiredBySite(): array
    {
        return $this->requiredBySite;
    }

    public function resolve(): ResolvedExtensions
    {
        return $this->resolver->resolve($this->installed->all(), $this->state->enabledIds());
    }

    public function isEnabled(string $id): bool
    {
        return \in_array($id, $this->state->enabledIds(), true);
    }

    /**
     * Why extensions can't be enabled or disabled at runtime, or null when they can.
     */
    public function readOnlyReason(): ?string
    {
        return $this->state->readOnlyReason();
    }

    /**
     * What {@see enable()} would enable: the given extensions plus missing requirements, in boot order.
     *
     * @param list<string> $ids
     *
     * @return list<ExtensionManifest>
     *
     * @throws UnknownExtensionException
     * @throws DependencyException
     * @throws ExtensionStateException
     */
    public function planEnable(array $ids): array
    {
        $this->assertNoThemes($ids);

        return $this->resolver->planEnable($this->installed->all(), $this->state->enabledIds(), $ids);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<ExtensionManifest> The extensions that were enabled, in boot order
     *
     * @throws UnknownExtensionException
     * @throws DependencyException
     * @throws ExtensionStateException
     */
    public function enable(array $ids): array
    {
        $this->assertWritable();
        $plan = $this->planEnable($ids);

        if ([] === $plan) {
            return [];
        }

        $this->state->enable(array_map(static fn (ExtensionManifest $m): string => $m->id, $plan));

        foreach ($plan as $manifest) {
            $this->dispatcher->dispatch(new ExtensionEnabled($manifest));
        }

        return $plan;
    }

    /**
     * What {@see disable()} would disable.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     *
     * @throws UnknownExtensionException
     * @throws DependencyException
     * @throws ExtensionStateException
     * @throws ExtensionRequiredBySiteException
     */
    public function planDisable(array $ids): array
    {
        $this->assertNoThemes($ids);
        $this->assertNotRequiredBySite($ids);
        $plan = $this->resolver->planDisable($this->installed->all(), $this->state->enabledIds(), $ids);
        // Also when disabling another would take one with it, as the extensions that require it go too.
        $this->assertNotRequiredBySite($plan);

        // Fields of an extension's type need the extension: the site's, a theme's, or an extension's that stays.
        foreach ($this->fieldTypeUses as $use) {
            if (\in_array($use['owner'], $plan, true) && !\in_array($use['by'], $plan, true)) {
                throw new DependencyException(\sprintf('"%s" can\'t be disabled because %s content type "%s" has a field "%s" of its type "%s". Remove the field first.', $use['owner'], ExtenderContext::SITE === $use['by'] ? 'the site\'s' : \sprintf('"%s"\'s', $use['by']), $use['contentType'], $use['field'], $use['type']), problem: DependencyProblem::FieldInUse, extension: $use['owner'], contentType: $use['contentType']);
            }
        }

        return $plan;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string> IDs of the extensions that were disabled
     *
     * @throws UnknownExtensionException
     * @throws DependencyException
     * @throws ExtensionStateException
     * @throws ExtensionRequiredBySiteException
     */
    public function disable(array $ids): array
    {
        $this->assertWritable();
        $plan = $this->planDisable($ids);

        if ([] === $plan) {
            return [];
        }

        // Dependents go first, so listeners never see an extension outlive what it requires.
        $order = array_reverse(array_values(array_filter(
            $this->resolve()->bootOrderIds(),
            static fn (string $id): bool => \in_array($id, $plan, true),
        )));
        $order = [...$order, ...array_diff($plan, $order)];

        $this->state->disable($plan);

        foreach ($order as $id) {
            $this->dispatcher->dispatch(new ExtensionDisabled($id, $this->installed->has($id) ? $this->installed->get($id) : null));
        }

        return $plan;
    }

    /**
     * @param list<string> $ids
     *
     * @throws UnknownExtensionException
     */
    private function assertNoThemes(array $ids): void
    {
        foreach ($ids as $id) {
            if ($this->installed->hasTheme($id)) {
                throw new UnknownExtensionException(\sprintf('"%s" is a theme, not an extension. Make it the site\'s theme with "bin/console quire:theme:use %1$s".', $id));
            }
        }
    }

    /**
     * @param list<string> $ids
     */
    private function assertNotRequiredBySite(array $ids): void
    {
        $required = array_values(array_intersect($this->requiredBySite, $ids));

        if ([] !== $required) {
            throw new ExtensionRequiredBySiteException($required);
        }
    }

    private function assertWritable(): void
    {
        $reason = $this->state->readOnlyReason();

        if (null !== $reason) {
            throw new ExtensionStateException($reason);
        }
    }
}
