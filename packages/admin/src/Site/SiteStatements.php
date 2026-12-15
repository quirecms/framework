<?php

declare(strict_types=1);

namespace Quire\Admin\Site;

use Psr\Log\LoggerInterface;
use Quire\Admin\Extend\Admin;
use Quire\Extension\InstalledExtensions;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Your site right now": what every provider the current user may ask says, what needs attention first.
 *
 * @internal
 */
final readonly class SiteStatements
{
    private const array ORDER = [SiteStatement::ATTENTION => 0, SiteStatement::LOCKED => 1, SiteStatement::OK => 2];

    /**
     * @param list<array{class: class-string<SiteStatementsInterface>, ability: ?string, owner: string}> $providers
     * @param ServiceLocator<SiteStatementsInterface>                                                    $services
     */
    public function __construct(
        #[Autowire(param: Admin::STATEMENTS_PARAMETER)]
        private array $providers,
        #[AutowireLocator(Admin::STATEMENTS_TAG)]
        private ServiceLocator $services,
        private Security $security,
        private InstalledExtensions $installed,
        private TranslatorInterface $translator,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return list<SiteStatement>
     */
    public function all(): array
    {
        $statements = [];

        foreach ($this->providers as $provider) {
            if (null !== $provider['ability'] && !$this->security->isGranted($provider['ability'])) {
                continue;
            }

            try {
                foreach ($this->services->get($provider['class'])->statements() as $statement) {
                    $statements[$statement->key] = $statement;
                }
            } catch (\Throwable $e) {
                $this->logger?->error('What "{extension}" says about the site couldn\'t be worked out: {message}', ['extension' => $provider['owner'], 'message' => $e->getMessage(), 'exception' => $e]);
                // Said, as silence would read as "all is well"
                $statements[$provider['class']] = new SiteStatement($provider['class'], SiteStatement::ATTENTION, $this->failed($provider['owner']), $this->translator->trans('Whoever runs the site finds the reason in its log.', [], 'quire-admin'));
            }
        }

        $statements = array_values($statements);
        // Stable: in the order they're declared within a tone
        usort($statements, static fn (SiteStatement $a, SiteStatement $b): int => self::ORDER[$a->tone] <=> self::ORDER[$b->tone]);

        return $statements;
    }

    private function failed(string $owner): string
    {
        return Admin::EXTENSION === $owner
            ? $this->translator->trans('Part of the site couldn\'t be checked.', [], 'quire-admin')
            : $this->translator->trans('{name} couldn\'t be checked.', ['name' => ($this->installed->extensionsAndThemes()[$owner] ?? null)->title ?? $owner], 'quire-admin');
    }
}
