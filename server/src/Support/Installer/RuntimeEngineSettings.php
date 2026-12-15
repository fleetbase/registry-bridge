<?php

namespace Fleetbase\RegistryBridge\Support\Installer;

/**
 * Settings this instance gives its runtime engines (`registry-bridge.installer.runtime_engines.config`,
 * `REGISTRY_RUNTIME_ENGINES_CONFIG`).
 *
 * An engine's ready-built console files carry the config they were built with. Values an engine used to
 * read from the console build's environment (an analytics key, a price id) are empty in files built for
 * the registry, and differ between instances. This setting supplies them: a JSON object keyed by engine
 * package, merged over each engine's `config` in the manifest the console reads at boot
 * (GET ~registry/v1/engines/runtime), so the engine's `config/environment` module returns them.
 *
 *     {"@acme/widgets-engine": {"analytics": {"key": "pk_123"}, "prices": {"annual": "price_1"}}}
 *
 * Objects merge key by key; any other value (a string, a number, null, a list) replaces what the engine
 * was built with. The manifest is public and read before sign-in: only values a browser may see belong here.
 */
class RuntimeEngineSettings
{
    /**
     * @param array<string, array<string, mixed>> $engines config by engine package
     * @param string|null                         $error   why the setting was not used
     */
    public function __construct(private readonly array $engines = [], public readonly ?string $error = null)
    {
    }

    /**
     * From the config value: an array (a published config file), a JSON object (the environment variable),
     * or nothing. A value that cannot be read gives no settings and says why in `$error`.
     */
    public static function from(mixed $value): self
    {
        if ($value === null || $value === '' || $value === []) {
            return new self();
        }

        if (is_string($value)) {
            $value = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return new self([], 'it is not valid JSON (' . json_last_error_msg() . ')');
            }
        }

        if (!self::isObject($value)) {
            return new self([], 'it must be a JSON object keyed by engine package');
        }

        $engines = [];
        $ignored = [];
        foreach ($value as $name => $config) {
            if (PackageName::isNpm((string) $name) && self::isObject($config)) {
                $engines[(string) $name] = $config;
            } else {
                $ignored[] = (string) $name;
            }
        }

        return new self($engines, $ignored === [] ? null : 'these entries are not an engine package with an object of settings: ' . implode(', ', $ignored));
    }

    public function isEmpty(): bool
    {
        return $this->engines === [];
    }

    /**
     * @return array<int, string> the engines that have settings
     */
    public function engines(): array
    {
        return array_keys($this->engines);
    }

    /**
     * A manifest entry with this instance's settings merged over its `config`.
     *
     * @param array<string, mixed> $engine
     *
     * @return array<string, mixed>
     */
    public function apply(array $engine): array
    {
        $settings = $this->engines[$engine['name'] ?? ''] ?? null;
        if ($settings === null) {
            return $engine;
        }

        $engine['config'] = self::merge(is_array($engine['config'] ?? null) ? $engine['config'] : [], $settings);

        return $engine;
    }

    /**
     * @param array<mixed> $base
     * @param array<mixed> $over
     *
     * @return array<mixed>
     */
    public static function merge(array $base, array $over): array
    {
        foreach ($over as $key => $value) {
            $base[$key] = self::isObject($value) && self::isObject($base[$key] ?? null) ? self::merge($base[$key], $value) : $value;
        }

        return $base;
    }

    /**
     * A decoded JSON object. An empty array counts: `{}` and `[]` decode to the same value.
     */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }
}
