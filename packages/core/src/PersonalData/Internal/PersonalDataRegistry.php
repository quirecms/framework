<?php

declare(strict_types=1);

namespace Quire\PersonalData\Internal;

use Quire\PersonalData\PersonalDataEraserInterface;
use Quire\PersonalData\PersonalDataExporterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every package's exporters and erasers, in the order of their IDs.
 *
 * @internal
 */
final readonly class PersonalDataRegistry
{
    public const string EXPORTER_TAG = 'quire.personal_data.exporter';

    public const string ERASER_TAG = 'quire.personal_data.eraser';

    public const string ID_PATTERN = '/^[a-z][a-z0-9-]*\.[a-z][a-z0-9_.-]*$/';

    /** @var array<string, PersonalDataExporterInterface> */
    private array $exporters;

    /** @var array<string, PersonalDataEraserInterface> */
    private array $erasers;

    /**
     * @param iterable<PersonalDataExporterInterface> $exporters
     * @param iterable<PersonalDataEraserInterface>   $erasers
     */
    public function __construct(
        #[AutowireIterator(self::EXPORTER_TAG)]
        iterable $exporters,
        #[AutowireIterator(self::ERASER_TAG)]
        iterable $erasers,
    ) {
        $this->exporters = $this->byId($exporters);
        $this->erasers = $this->byId($erasers);
    }

    /**
     * @return array<string, PersonalDataExporterInterface>
     */
    public function exporters(): array
    {
        return $this->exporters;
    }

    /**
     * @return array<string, PersonalDataEraserInterface>
     */
    public function erasers(): array
    {
        return $this->erasers;
    }

    /**
     * @template T of PersonalDataExporterInterface|PersonalDataEraserInterface
     *
     * @param iterable<T> $services
     *
     * @return array<string, T>
     */
    private function byId(iterable $services): array
    {
        $byId = [];

        foreach ($services as $service) {
            $id = $service->id();

            if (1 !== preg_match(self::ID_PATTERN, $id)) {
                throw new \LogicException(\sprintf('"%s" (%s) isn\'t a valid ID for personal data: the owner\'s ID, a dot, and a name, e.g. "acme-shop.orders".', $id, $service::class));
            }

            if (isset($byId[$id])) {
                throw new \LogicException(\sprintf('Two services take part in personal data requests as "%s": %s and %s.', $id, $byId[$id]::class, $service::class));
            }

            $byId[$id] = $service;
        }

        ksort($byId);

        return $byId;
    }
}
