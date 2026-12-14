<?php

declare(strict_types=1);

namespace Quire\Admin\Site;

use Quire\Settings\Settings;
use Quire\Settings\SettingsSchema;
use Quire\Translation\Labels;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Asks before a setting keeps less than now, which deletes something for good (see
 * {@see \Quire\Settings\SettingDefinition::$lowering}): whoever changes settings for a person puts the new values
 * to it first, and sends its answer instead of changing anything. It says what is deleted, and repeats the request with
 * the old and the new value confirmed. Should either be another by then, it asks again.
 *
 * A page; with JavaScript, a dialog over the page the request came from.
 *
 * @internal
 */
final readonly class LoweringQuestion
{
    /** The confirmed changes in the request: by key, the old and the new value */
    private const string FIELD = 'lower';

    /** Tells the admin's script to show the answer in a dialog */
    private const string HEADER = 'Quire-Dialog';

    public function __construct(
        private SettingsSchema $schema,
        private Settings $settings,
        private SettingsForm $form,
        private Labels $labels,
        private Environment $twig,
    ) {
    }

    /**
     * The question, or null when there's nothing to ask: none of the values is lower in that way, the person
     * confirmed it, or it would be refused anyway.
     *
     * @param array<string, mixed> $values The new values, by key
     * @param string               $cancel Where "Cancel" leads without the dialog
     * @param int                  $saved  How many other settings of the same form are saved already
     */
    public function ask(Request $request, array $values, string $cancel, int $saved = 0): ?Response
    {
        $changes = [];

        foreach ($values as $key => $value) {
            $definition = $this->schema->get($key);
            $now = $this->settings->get($key);

            if ($definition->lowers($now, $value) && !$this->isConfirmed($request, $key, $value) && null === $this->settings->problem($key, $value) && null === $this->form->refusal($key, $value)) {
                $changes[$key] = ['label' => $this->labels->setting($definition), 'from' => $this->form->shown($definition, $now), 'to' => $this->form->shown($definition, $value), 'deletes' => $this->deletes($key, $value), 'token' => $this->token($now, $value)];
            }
        }

        if ([] === $changes) {
            return null;
        }

        $sent = $request->request->all();

        // Of a form of settings, only those asked about: the others are saved already and may have changed by then,
        // and what was typed into a sensitive one is never shown.
        if (isset($sent['settings'])) {
            $sent['settings'] = array_intersect_key($request->request->all('settings'), $changes);
        }

        // What was confirmed already stays so
        $fields = [...$sent, self::FIELD => [...$request->request->all(self::FIELD), ...array_map(static fn (array $change): string => $change['token'], $changes)]];

        return new Response($this->twig->render('@quire_admin/site/settings_lowering.html.twig', [
            'changes' => $changes,
            'action' => $request->getRequestUri(),
            'fields' => $this->flat($fields),
            'cancel' => $cancel,
            'saved' => $saved,
        ]), Response::HTTP_UNPROCESSABLE_ENTITY, [self::HEADER => 'lowering']);
    }

    /**
     * Whether the person confirmed going from the value as it is now to this one.
     */
    public function isConfirmed(Request $request, string $key, mixed $value): bool
    {
        return $this->token($this->settings->get($key), $value) === ($request->request->all(self::FIELD)[$key] ?? null);
    }

    /**
     * What setting it to the value deletes, e.g. beside the change in an import, or null.
     */
    public function deletes(string $key, mixed $value): ?string
    {
        $definition = $this->schema->get($key);

        return $definition->lowers($this->settings->get($key), $value) ? $this->labels->owned((string) $definition->lowering, $definition->owner, ['value' => $value]) : null;
    }

    private function token(mixed $from, mixed $to): string
    {
        return json_encode([$from, $to], \JSON_THROW_ON_ERROR);
    }

    /**
     * The request's fields as a form sends them: "settings[site.title]" and its value.
     *
     * @param array<mixed> $fields
     *
     * @return array<string, string>
     */
    private function flat(array $fields, string $prefix = ''): array
    {
        $flat = [];

        foreach ($fields as $name => $value) {
            $name = '' === $prefix ? (string) $name : $prefix.'['.$name.']';
            $flat += \is_array($value) ? $this->flat($value, $name) : [$name => \is_scalar($value) ? (string) $value : ''];
        }

        return $flat;
    }
}
