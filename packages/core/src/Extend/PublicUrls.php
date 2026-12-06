<?php

declare(strict_types=1);

namespace Quire\Extend;

use Quire\PublicUrl\PublicUrlProviderInterface;

/**
 * Lists an extension's pages that anyone may see, for the sitemap and whatever else lists the site's
 * pages. Content items, the lists and the homepage are listed already.
 *
 *     new Extend\PublicUrls()
 *         ->provider('newsletter', NewsletterUrls::class);
 *
 * The key names the provider's part of the sitemap (/sitemap-newsletter-1.xml): lowercase letters,
 * digits and hyphens, as extension IDs are. "home", and keys starting with "content-" or "list-", are
 * Quire's own.
 *
 * @api
 */
final class PublicUrls implements ExtenderInterface
{
    /** @internal Parameter: list<{key, class, owner}> */
    public const string PARAMETER = 'quire.public_url_providers';

    /** @internal Tag of the providers' services */
    public const string TAG = 'quire.public_url_provider';

    /** A provider's key: as an extension's ID */
    public const string KEY_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    private const int KEY_MAX = 64;

    /** @var list<array{key: string, class: string}> */
    private array $providers = [];

    /**
     * @param class-string<PublicUrlProviderInterface> $class A service
     */
    public function provider(string $key, string $class): self
    {
        $this->providers[] = ['key' => $key, 'class' => $class];

        return $this;
    }

    public function extend(ExtenderContext $context): void
    {
        /** @var list<array{key: string, class: string, owner: string}> $registered */
        $registered = $context->container()->getParameterBag()->all()[self::PARAMETER] ?? [];
        $taken = array_column($registered, 'owner', 'key');

        foreach ($this->providers as $provider) {
            $where = \sprintf('Extend\PublicUrls::provider("%s")', $provider['key']);

            $error = match (true) {
                \strlen($provider['key']) > self::KEY_MAX || 1 !== preg_match(self::KEY_PATTERN, $provider['key']) => \sprintf('A key is lowercase letters, digits and single hyphens, at most %d characters, e.g. "newsletter".', self::KEY_MAX),
                self::isReserved($provider['key']) => 'The key "home", and keys starting with "content-" or "list-", are Quire\'s own.',
                isset($taken[$provider['key']]) => \sprintf('The key is already used by "%s".', $taken[$provider['key']]),
                !class_exists($provider['class']) || !is_a($provider['class'], PublicUrlProviderInterface::class, true) => \sprintf('Providers are classes implementing %s.', PublicUrlProviderInterface::class),
                default => null,
            };

            if (null !== $error) {
                throw $context->error($where, $error);
            }

            $taken[$provider['key']] = $context->id;
            $context->service($provider['class'])->addTag(self::TAG);
            $context->appendToParameter(self::PARAMETER, [...$provider, 'owner' => $context->id]);
        }
    }

    /**
     * @internal
     */
    public static function isReserved(string $key): bool
    {
        return 'home' === $key || str_starts_with($key, 'content-') || str_starts_with($key, 'list-');
    }
}
