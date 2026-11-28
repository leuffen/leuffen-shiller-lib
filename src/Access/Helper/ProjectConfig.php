<?php

declare(strict_types=1);

namespace Leuffen\Shiller\Access\Helper;

use Leuffen\Shiller\Access\Adapter\Adapter;
use Leuffen\Shiller\Access\Adapter\JekyllLegacyAdapterV1_0;
use Leuffen\Shiller\Access\Adapter\JekyllPolyglotAdapterV1_0;
use Leuffen\Shiller\Access\Exception\ConfigurationException;

/** Validiert die Projektkonfiguration und registriert konkrete Adapterversionen. */
final class ProjectConfig
{
    private const ADAPTERS = [
        'jekyll-legacy:1.0' => JekyllLegacyAdapterV1_0::class,
        'jekyll-polyglot:1.0' => JekyllPolyglotAdapterV1_0::class,
    ];

    /** @return array<string, mixed> */
    public static function validate(mixed $config, string $path = '.shiller.yml'): array
    {
        if (!is_array($config)) {
            throw new ConfigurationException("Invalid Shiller config: $path");
        }

        $version = $config['version'] ?? null;
        if ($version !== '1.0' && $version !== 1.0) {
            throw new ConfigurationException("Invalid or missing version in $path; expected 1.0");
        }

        self::adapterClass($config['adapter'] ?? null, $path);

        $ai = $config['ai'] ?? [];
        if (is_array($ai) && array_key_exists('allow_protected_resource_writes', $ai)
            && !is_bool($ai['allow_protected_resource_writes'])) {
            throw new ConfigurationException("Invalid ai.allow_protected_resource_writes in $path; expected true or false");
        }

        return $config;
    }

    /** @return class-string<Adapter> */
    public static function adapterClass(mixed $id, string $path = '.shiller.yml'): string
    {
        if (!is_string($id) || !isset(self::ADAPTERS[$id])) {
            throw new ConfigurationException(
                "Invalid or missing adapter in $path; expected one of: " . implode(', ', array_keys(self::ADAPTERS)),
            );
        }

        return self::ADAPTERS[$id];
    }
}
