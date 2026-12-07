<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Admin;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Admin\Content\Form\AcceptsFilesInterface;
use Quire\Admin\Content\Form\FieldControl;
use Quire\Admin\Content\Form\FieldWidgetInterface;
use Quire\Admin\Content\Form\InvalidInputException;
use Quire\Content\Content;
use Quire\Content\Field\FieldDefinition;
use Quire\Media\FileField;
use Quire\Media\Internal\UploadRefusedException;
use Quire\Media\Internal\Uploads;
use Quire\User\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Markup;

/**
 * The editor's control for file fields: the current file, a file input to replace it, Remove, and for
 * images their alt text. It works without JavaScript: the file is sent with the form on saving.
 *
 * What the form sends back names the file by ID only; the rest of the value is read from storage. A save
 * may refer only to a file the item already uses or one the same person just uploaded, so an ID copied
 * from elsewhere can't attach another item's private file.
 *
 * @internal
 */
final readonly class FileWidget implements FieldWidgetInterface, AcceptsFilesInterface
{
    /** Uploads per person per hour */
    public const int UPLOADS_PER_HOUR = 60;

    private RateLimiterFactory $limiter;

    public function __construct(
        private Uploads $uploads,
        private Security $security,
        private RequestStack $requests,
        private TranslatorInterface $translator,
        private Environment $twig,
        #[Autowire(service: 'quire.rate_limiter')]
        CacheItemPoolInterface $cache,
    ) {
        $this->limiter = new RateLimiterFactory(['id' => 'quire_media_upload', 'policy' => 'sliding_window', 'limit' => self::UPLOADS_PER_HOUR, 'interval' => '1 hour'], new CacheStorage($cache));
    }

    public function render(FieldDefinition $field, mixed $value, FieldControl $control): Markup
    {
        return new Markup($this->twig->render('@quire_media/widget.html.twig', [
            'field' => $field,
            // After a refused save the form shows what was sent: only a stored file's value is shown as one
            'value' => \is_array($value) && \is_string($value['id'] ?? null) && \is_string($value['name'] ?? null) && \is_string($value['type'] ?? null) && \is_int($value['size'] ?? null) ? $value : null,
            'control' => $control,
            'accept' => implode(',', FileField::acceptedTypes($field)),
            'kinds' => FileField::kinds($field),
            'limit' => intdiv($this->uploads->limit($field), 1_048_576),
            'item' => $this->itemId(),
        ]), 'UTF-8');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function value(FieldDefinition $field, mixed $submitted): ?array
    {
        if (!\is_array($submitted) || isset($submitted['remove']) || !\is_string($submitted['id'] ?? null) || '' === $submitted['id']) {
            return null;
        }

        $id = $submitted['id'];

        // Whether they may refer to it is checked when it's saved (FileReferenceGuard), for every writer
        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) {
            throw new InvalidInputException($this->translator->trans('Choose the file again: this one can\'t be used here.', [], 'quire-media'));
        }

        $value = $this->uploads->value($id, $field, \is_string($submitted['name'] ?? null) ? $submitted['name'] : 'file')
            ?? throw new InvalidInputException($this->translator->trans('Choose the file again: this one can\'t be used here.', [], 'quire-media'));

        return $this->withAlt($value, $submitted);
    }

    /**
     * @return array<string, mixed>
     */
    public function valueWithFile(FieldDefinition $field, mixed $submitted, UploadedFile $file, ?Content $item): array
    {
        $userId = $this->userId();

        if (!$this->limiter->create($userId ?? 'anonymous')->consume()->isAccepted()) {
            throw new InvalidInputException($this->translator->trans('You\'ve uploaded many files in the last hour. Try again later.', [], 'quire-media'));
        }

        try {
            $value = $this->uploads->store($file, $field, $userId);
        } catch (UploadRefusedException $e) {
            throw new InvalidInputException($this->translator->trans($e->getMessage(), $e->parameters, 'quire-media'), $e->getCode(), $e);
        }

        return $this->withAlt($value, \is_array($submitted) ? $submitted : []);
    }

    /**
     * @param array<string, mixed> $value
     * @param array<mixed>         $submitted
     *
     * @return array<string, mixed>
     */
    private function withAlt(array $value, array $submitted): array
    {
        if (!isset($value['width'])) {
            return $value;
        }

        $alt = \is_string($submitted['alt'] ?? null) ? trim($submitted['alt']) : '';

        // Decorative: alt="" on purpose. No text and not decorative: left out, for the alt-text check to report (Internal\Check).
        return match (true) {
            isset($submitted['decorative']) => [...$value, 'alt' => ''],
            '' !== $alt => [...$value, 'alt' => mb_substr($alt, 0, 1000)],
            default => $value,
        };
    }

    private function itemId(): ?string
    {
        $parameters = $this->requests->getCurrentRequest()?->attributes->get('_route_params');
        $id = \is_array($parameters) ? $parameters['id'] ?? null : null;

        return \is_string($id) && '' !== $id ? $id : null;
    }

    private function userId(): ?string
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user->id : null;
    }
}
