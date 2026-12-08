<?php

declare(strict_types=1);

namespace TTDF\Theme;

use TTDF\Compat\Typecho;
use TTDF\Framework;
use TTDF\Hooks\Hooks;
use TTDF\Http\Rest\Prefixes;
use TTDF\Support\Color;
use TTDF\Support\Escaper;

final class Settings
{
    /**
     * Targets declared through a field's `implies` map, keyed by target name.
     *
     * @var array<string, list<array{source: string, value: mixed}>>|null
     */
    private static ?array $implicationTargets = null;

    /**
     * Typecho calls this only from the admin theme-options screen.
     *
     * @param object $form
     */
    public static function config(object $form): void
    {
        if (Customizer::isRequested()) {
            Customizer::render();

            return;
        }

        Customizer::ensureBridge();

        $options = Options::instance();
        $initializationError = '';
        try {
            $options->ensureInstalled();
        } catch (\Throwable $exception) {
            error_log('TTDF settings storage initialization failed: ' . $exception->getMessage());
            $initializationError = '主题设置存储初始化失败，请检查数据库权限或设置表结构。';
        }

        $indexUrl = Typecho::indexUrl();
        if ($indexUrl === '') {
            $indexUrl = Typecho::siteUrl();
        }

        $payload = [
            'apiUrl' => rtrim($indexUrl, '/')
                . '/'
                . Prefixes::v1()
                . '/admin',
            'nonce' => Typecho::securityToken(),
            'themeName' => Typecho::themeName(),
            'themeVersion' => Typecho::themeVersion(),
            'ttdfVersion' => Framework::VERSION,
            'initError' => $initializationError,
            'customizerUrl' => Customizer::url(),
        ];

        echo '<div id="options-app"></div>' . PHP_EOL;
        echo '<script>window.ttdfOptionsInfo = ' . Escaper::js($payload) . ';</script>' . PHP_EOL;

        Assets::printStaticStyles(['app.css']);
        Assets::printStaticModules(['options.js']);
    }

    /**
     * @param object $layout
     */
    public static function fields(object $layout): void
    {
        $fields = Fields::declarations(self::root());
        if ($fields !== []) {
            Fields::addToLayout($layout, $fields);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function tabs(): array
    {
        return Schema::tabs(self::root());
    }

    /**
     * @return array<string, mixed>
     */
    public static function values(): array
    {
        return self::applyImplications(self::rawValues());
    }

    /**
     * Resolve one effective setting after schema defaults and `implies`
     * dependencies have been applied.
     */
    public static function value(string $name, mixed $default = null): mixed
    {
        $values = self::values();

        return array_key_exists($name, $values) ? $values[$name] : $default;
    }

    /**
     * Return the value a dependency forces for `$name`, or null when no rule
     * is active. This lets runtime configuration honor cross-field switches
     * without treating every schema default as an explicit stored value.
     */
    public static function impliedValue(string $name): mixed
    {
        if (Schema::isLoading()) {
            return null;
        }

        $rules = self::implicationTargets()[$name] ?? null;
        if ($rules === null || $rules === []) {
            return null;
        }

        $raw = self::rawValues();
        $effective = self::applyImplications($raw);

        foreach ($rules as $rule) {
            if (($effective[$rule['source']] ?? null) === true) {
                $field = Schema::fields(self::root())[$name] ?? null;
                if (!is_array($field)) {
                    return $rule['value'];
                }

                return self::normalizeValue($field, $rule['value']);
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function rawValues(): array
    {
        $options = Options::instance();
        $values = [];

        foreach (Schema::fields(self::root()) as $name => $field) {
            $stored = $options->get($name, null);
            $value = $stored === null ? ($field['value'] ?? '') : $stored;
            $values[$name] = self::normalizeValue($field, $value);
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function validate(array $input): array
    {
        $fields = Schema::fields(self::root());
        $result = [];

        foreach ($fields as $name => $field) {
            if (!array_key_exists($name, $input)) {
                continue;
            }

            $result[$name] = self::normalizeValue($field, $input[$name]);
        }

        $current = self::rawValues();
        $effective = self::applyImplications(array_merge($current, $result));

        foreach (self::implicationTargets() as $target => $rules) {
            foreach ($rules as $rule) {
                if (($effective[$rule['source']] ?? null) !== true) {
                    continue;
                }

                $result[$target] = $effective[$target];
                break;
            }
        }

        return $result;
    }

    /**
     * Force dependent switches declared with `implies` when their source is
     * enabled. Dependencies only force `true`; they never turn unrelated
     * settings off.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function applyImplications(array $values): array
    {
        if (self::implicationTargets() === []) {
            return $values;
        }

        $fields = Schema::fields(self::root());

        foreach (self::implicationTargets() as $target => $rules) {
            foreach ($rules as $rule) {
                if (($values[$rule['source']] ?? null) !== true) {
                    continue;
                }

                $field = $fields[$target] ?? null;
                $values[$target] = is_array($field)
                    ? self::normalizeValue($field, $rule['value'])
                    : $rule['value'];
                break;
            }
        }

        return $values;
    }

    /**
     * @return array<string, list<array{source: string, value: mixed}>>
     */
    private static function implicationTargets(): array
    {
        if (self::$implicationTargets !== null) {
            return self::$implicationTargets;
        }

        $fields = Schema::fields(self::root());
        $targets = [];

        foreach ($fields as $source => $field) {
            $rules = $field['implies'] ?? null;
            if (!is_array($rules)) {
                continue;
            }

            foreach ($rules as $target => $forced) {
                if (
                    !is_string($target)
                    || !isset($fields[$target])
                    || ($fields[$target]['type'] ?? '') !== 'Switch'
                ) {
                    continue;
                }

                $targets[$target][] = [
                    'source' => $source,
                    'value' => $forced,
                ];
            }
        }

        return self::$implicationTargets = $targets;
    }

    public static function reset(): void
    {
        self::$implicationTargets = null;
    }

    /**
     * Resolve how a field stores its media value.
     *
     * `type => 'Media'` is a dedicated picker and stores the attachment cid,
     * while `Text` / `Textarea` keep their editable control and store the
     * media URL the library wrote into it.
     *
     * @param array<string, mixed> $field
     * @return 'reference'|'url'|null
     */
    public static function mediaMode(array $field): ?string
    {
        $type = (string) ($field['type'] ?? 'Text');

        if ($type === 'Media') {
            return 'reference';
        }

        if (!in_array($type, ['Text', 'Textarea'], true)) {
            return null;
        }

        $media = $field['media'] ?? false;
        if (is_bool($media)) {
            return $media ? 'url' : null;
        }

        if (is_array($media)) {
            return ($media['enabled'] ?? true) !== false ? 'url' : null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $field
     */
    public static function isMediaField(array $field): bool
    {
        return self::mediaMode($field) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function export(): array
    {
        return [
            'meta' => [
                'theme' => Typecho::themeName(),
                'themeVersion' => Typecho::themeVersion(),
                'frameworkVersion' => Framework::VERSION,
                'exportedAt' => date('c'),
            ],
            'settings' => self::values(),
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function import(array $settings): int
    {
        $validated = self::validate($settings);
        self::save($validated);

        return count($validated);
    }

    /**
     * Save one validated JSON document for the active theme.
     *
     * @param array<string, mixed> $input
     */
    public static function save(array $input): int
    {
        $validated = self::validate($input);
        if ($validated === []) {
            return 0;
        }

        $options = Options::instance();
        $options->ensureInstalled();
        $options->merge($validated);

        /*
         * Themes own their tables and migrations, but they must not run them on
         * every front-end request. This is the single post-save extension point
         * for idempotent schema work.
         */
        Hooks::doAction('framework.settings.saved', $validated, Typecho::themeName());

        return count($validated);
    }

    public static function backup(): ?string
    {
        $options = Options::instance();
        $options->ensureInstalled();

        return $options->backup();
    }

    /**
     * @return list<array{key: string, timestamp: int, count: int}>
     */
    public static function backups(): array
    {
        return array_map(
            static fn (array $backup): array => [
                'key' => $backup['key'],
                'timestamp' => $backup['timestamp'],
                'count' => count($backup['settings']),
            ],
            Options::instance()->backups()
        );
    }

    public static function restore(string $key): bool
    {
        return Options::instance()->restore($key);
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'tabs' => self::tabs(),
            'fields' => Schema::fields(self::root()),
            'templateSlots' => Templates::SLOTS,
            'components' => Templates::available(self::root()),
            'categories' => self::categoryOptions(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function formData(): array
    {
        return self::values();
    }

    /**
     * @return array<string, mixed>
     */
    public static function themeInfo(): array
    {
        return [
            'themeName' => Typecho::themeName(),
            'themeVersion' => Typecho::themeVersion(),
            'ttdfVersion' => Framework::VERSION,
            'typechoVersion' => Typecho::version(),
            'components' => Templates::available(self::root()),
            'templateSlots' => Templates::SLOTS,
        ];
    }

    /**
     * Category choices for the settings UI. The theme config stays declarative:
     * a `Category` field is hydrated from Typecho at request time instead of
     * storing a stale category list in PHP.
     *
     * @return array<string, string>
     */
    public static function categoryOptions(): array
    {
        if (!class_exists('Widget\\Metas\\Category\\Rows')) {
            return [];
        }

        $items = [];
        try {
            $rows = \Widget\Metas\Category\Rows::alloc();
            while ($rows->next()) {
                $slug = trim((string) ($rows->slug ?? ''));
                $name = trim((string) ($rows->name ?? ''));
                if ($slug === '' || $name === '') {
                    continue;
                }
                $items[$slug] = $name;
            }
        } catch (\Throwable $exception) {
            error_log('TTDF settings category lookup failed: ' . $exception->getMessage());
        }

        return $items;
    }

    private static function root(): string
    {
        $root = Framework::root();

        return $root !== '' ? $root : dirname(__DIR__, 5);
    }

    /**
     * Normalize a page-block list.
     *
     * The canonical value is an ordered list of `{name, variant?, data?}`
     * objects. The legacy `name` / `name:variant` string form is still
     * accepted so themes can upgrade without rewriting stored settings.
     * Identical entries are collapsed; the same block may appear more than
     * once as long as its variant or custom data differs.
     *
     * @param array<string, mixed> $field
     * @return list<array<string, mixed>>
     */
    private static function normalizeBlocks(mixed $value, array $field): array
    {
        $items = is_string($value)
            ? preg_split('/[\r\n,]+/', $value)
            : (is_array($value) ? $value : []);

        if (!is_array($items)) {
            return [];
        }

        $catalog = self::blockCatalog($field);
        $blocks = [];
        $seen = [];

        foreach ($items as $item) {
            $block = self::normalizeBlockEntry($item, $catalog);
            if ($block === null) {
                continue;
            }

            $fingerprint = json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($fingerprint)) {
                if (isset($seen[$fingerprint])) {
                    continue;
                }

                $seen[$fingerprint] = true;
            }

            $blocks[] = $block;
        }

        return $blocks;
    }

    /**
     * Declared blocks for one Blocks field, keyed by block name.
     *
     * @param array<string, mixed> $field
     * @return array<string, array<string, mixed>>
     */
    private static function blockCatalog(array $field): array
    {
        $options = $field['options'] ?? [];
        if (!is_array($options)) {
            return [];
        }

        $catalog = [];
        foreach ($options as $name => $definition) {
            $name = (string) $name;
            if (preg_match('/^[a-z][a-z0-9-]*$/', $name) !== 1) {
                continue;
            }

            $catalog[$name] = is_array($definition) ? $definition : ['label' => (string) $definition];
        }

        return $catalog;
    }

    /**
     * @param array<string, array<string, mixed>> $catalog
     * @return array<string, mixed>|null
     */
    private static function normalizeBlockEntry(mixed $item, array $catalog): ?array
    {
        $values = [];

        if (is_string($item)) {
            $parts = explode(':', trim($item), 2);
            $name = trim($parts[0]);
            $variant = isset($parts[1]) ? trim($parts[1]) : '';
        } elseif (is_array($item)) {
            $name = trim((string) ($item['name'] ?? ($item['block'] ?? '')));
            $variant = trim((string) ($item['variant'] ?? ''));
            $values = isset($item['data']) && is_array($item['data']) ? $item['data'] : [];
        } else {
            return null;
        }

        if (preg_match('/^[a-z][a-z0-9-]*$/', $name) !== 1) {
            return null;
        }

        if ($variant !== '' && preg_match('/^[a-z][a-z0-9-]*$/', $variant) !== 1) {
            return null;
        }

        $entry = ['name' => $name];
        if ($variant !== '') {
            $entry['variant'] = $variant;
        }

        $data = self::normalizeBlockData($catalog[$name]['fields'] ?? [], $values);
        if ($data !== []) {
            $entry['data'] = $data;
        }

        return $entry;
    }

    /**
     * Keep only declared custom-data keys and normalize each value with the
     * same rules as a top-level theme field.
     *
     * @param mixed $declared
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function normalizeBlockData(mixed $declared, array $values): array
    {
        return self::normalizeNestedData($declared, $values, ['Blocks', 'Html']);
    }

    /**
     * Normalize nested field data used by Blocks and Accordion settings.
     *
     * @param mixed $declared
     * @param array<string, mixed> $values
     * @param list<string> $blockedTypes
     * @return array<string, mixed>
     */
    private static function normalizeNestedData(mixed $declared, array $values, array $blockedTypes): array
    {
        if (!is_array($declared) || $values === []) {
            return [];
        }

        $data = [];
        $used = [];

        foreach ($declared as $index => $field) {
            if (!is_array($field)) {
                continue;
            }

            $name = (string) ($field['name'] ?? ('field-' . $index));
            if (preg_match('/^[A-Za-z0-9_]{1,100}$/', $name) !== 1 || isset($used[$name])) {
                continue;
            }
            $used[$name] = true;

            if (!array_key_exists($name, $values)) {
                continue;
            }

            $type = (string) ($field['type'] ?? 'Text');
            if (in_array($type, $blockedTypes, true)) {
                continue;
            }

            $normalized = self::normalizeValue($field, $values[$name]);
            if (is_string($normalized)) {
                $normalized = trim($normalized);
            }
            if ($normalized === '' || $normalized === [] || $normalized === null) {
                continue;
            }

            $data[$name] = $normalized;
        }

        return $data;
    }

    /**
     * Normalize an accordion field into a channel map.
     *
     * Each declared option renders as one collapsible channel. Values may be
     * stored as an associative map or as a list of `{name, data}` entries so
     * clients can opt into the clearer list representation without losing
     * compatibility with the canonical object form.
     *
     * @param array<string, mixed> $field
     * @return array<string, array<string, mixed>>
     */
    private static function normalizeAccordion(mixed $value, array $field): array
    {
        $catalog = self::accordionCatalog($field);
        if ($catalog === []) {
            return [];
        }

        $input = self::accordionInput($value);
        $channels = [];

        foreach ($catalog as $name => $definition) {
            if (!array_key_exists($name, $input)) {
                continue;
            }

            $data = self::normalizeNestedData(
                $definition['fields'] ?? [],
                $input[$name],
                ['Blocks', 'Accordion', 'Html']
            );
            if ($data !== []) {
                $channels[$name] = $data;
            }
        }

        return $channels;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, array<string, mixed>>
     */
    private static function accordionCatalog(array $field): array
    {
        $options = $field['options'] ?? [];
        if (!is_array($options)) {
            return [];
        }

        $catalog = [];
        foreach ($options as $key => $definition) {
            $name = is_string($key) ? $key : '';
            if ($name === '' && is_array($definition)) {
                $name = trim((string) ($definition['name'] ?? ($definition['value'] ?? '')));
            }
            if (preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $name) !== 1) {
                continue;
            }

            $catalog[$name] = is_array($definition) ? $definition : ['label' => (string) $definition];
        }

        return $catalog;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function accordionInput(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $input = [];
        if (array_is_list($value)) {
            foreach ($value as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $name = trim((string) ($item['name'] ?? ($item['channel'] ?? '')));
                $data = isset($item['data']) && is_array($item['data'])
                    ? $item['data']
                    : (isset($item['fields']) && is_array($item['fields']) ? $item['fields'] : []);
                if ($name !== '') {
                    $input[$name] = $data;
                }
            }

            return $input;
        }

        foreach ($value as $name => $data) {
            if (is_string($name) && is_array($data)) {
                $input[$name] = $data;
            }
        }

        return $input;
    }

    /**
     * Normalize one schema value for both persisted reads and writes.
     *
     * @param array<string, mixed> $field
     */
    public static function normalizeValue(array $field, mixed $value): mixed
    {
        $type = (string) ($field['type'] ?? 'Text');
        $mediaMode = self::mediaMode($field);

        if ($mediaMode === 'reference') {
            $value = is_scalar($value) ? trim((string) $value) : '';

            return ctype_digit($value) && (int) $value > 0 ? $value : '';
        }

        if ($mediaMode === 'url') {
            return $type === 'Textarea'
                ? Media::normalizeUrlList($value)
                : Media::normalizeUrl($value);
        }

        if ($type === 'TemplateMap') {
            return Templates::filterMap(
                Templates::normalizeMap(is_array($value) ? $value : []),
                Templates::allowedComponents($field)
            );
        }

        if ($type === 'Blocks') {
            return self::normalizeBlocks($value, $field);
        }

        if ($type === 'Accordion') {
            return self::normalizeAccordion($value, $field);
        }

        if ($type === 'Nav') {
            return self::normalizeNav($value);
        }

        if ($type === 'Slides') {
            return self::normalizeSlides($value);
        }

        if ($type === 'Autocomplete') {
            $items = is_string($value)
                ? explode(',', $value)
                : (is_array($value) ? $value : []);
            $limit = isset($field['maxItems']) && is_numeric($field['maxItems'])
                ? max(1, min(64, (int) $field['maxItems']))
                : 64;
            $result = [];
            foreach ($items as $item) {
                if (!is_scalar($item)) {
                    continue;
                }
                $item = trim((string) $item);
                if ($item === '' || in_array($item, $result, true)) {
                    continue;
                }
                $result[] = $item;
                if (count($result) >= $limit) {
                    break;
                }
            }

            return $result;
        }

        if (in_array($type, ['Checkbox', 'Tags', 'AddList', 'Cascader', 'Transfer'], true)) {
            if (is_string($value)) {
                return array_values(array_filter(array_map('trim', explode(',', $value))));
            }

            return is_array($value) ? $value : [];
        }

        if ($type === 'Switch') {
            return is_bool($value)
                ? $value
                : (is_scalar($value)
                    && in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true));
        }

        if ($type === 'ColorPicker') {
            return Color::normalize($value);
        }

        if (in_array($type, ['Number', 'Slider'], true)) {
            if (!is_numeric($value)) {
                return 0;
            }

            if (is_int($value) || (is_string($value) && preg_match('/^[+-]?\d+$/', trim($value)) === 1)) {
                return (int) $value;
            }

            return (float) $value;
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @return list<array{label: string, url: string, icon: string, children: list<array{label: string, url: string, icon: string}>}>
     */
    private static function normalizeNav(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $items = [];
        foreach (array_slice($value, 0, 12) as $item) {
            if (!is_array($item)) {
                continue;
            }

            $label = trim((string) ($item['label'] ?? ''));
            $url = self::navUrl($item['url'] ?? '');
            if ($label === '' || $url === '') {
                continue;
            }

            $children = [];
            $rawChildren = isset($item['children']) && is_array($item['children'])
                ? $item['children']
                : [];
            foreach (array_slice($rawChildren, 0, 8) as $child) {
                if (!is_array($child)) {
                    continue;
                }

                $childLabel = trim((string) ($child['label'] ?? ''));
                $childUrl = self::navUrl($child['url'] ?? '');
                if ($childLabel === '' || $childUrl === '') {
                    continue;
                }

                $children[] = [
                    'label' => $childLabel,
                    'url' => $childUrl,
                    'icon' => self::navIcon($child['icon'] ?? ''),
                ];
            }

            $items[] = [
                'label' => $label,
                'url' => $url,
                'icon' => self::navIcon($item['icon'] ?? ''),
                'children' => $children,
            ];
        }

        return $items;
    }

    private static function navIcon(mixed $value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $icon = strtolower(trim((string) $value));

        return preg_match('/^[a-z0-9-]{1,48}$/D', $icon) === 1 ? $icon : '';
    }

    /**
     * @return list<array{image: string, title: string, description: string, url: string}>
     */
    private static function normalizeSlides(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $slides = [];
        foreach (array_slice($value, 0, 12) as $slide) {
            if (!is_array($slide)) {
                continue;
            }

            $image = Media::normalizeUrl($slide['image'] ?? '');
            $title = trim((string) ($slide['title'] ?? ''));
            $description = trim((string) ($slide['description'] ?? ''));
            $url = self::navUrl($slide['url'] ?? '');

            if ($image === '' && $title === '' && $description === '') {
                continue;
            }

            $slides[] = [
                'image' => $image,
                'title' => $title,
                'description' => $description,
                'url' => $url,
            ];
        }

        return $slides;
    }

    private static function navUrl(mixed $value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        if (str_starts_with($value, '#') || str_starts_with($value, '/')) {
            return str_contains($value, '..')
                || str_contains($value, '\\')
                || str_contains($value, "\0")
                || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
                    ? ''
                    : $value;
        }

        return preg_match('#^https?://#i', $value) === 1 ? $value : '';
    }
}
