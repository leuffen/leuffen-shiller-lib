<?php

declare(strict_types=1);

namespace Leuffen\Shiller\Access\Helper;

use DateTimeImmutable;
use Leuffen\Shiller\Access\Exception\ConfigurationException;
use Leuffen\Shiller\Access\Exception\StorageException;
use Leuffen\Shiller\Access\Exception\ValidationException;
use Symfony\Component\Yaml\Exception\DumpException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class Codec
{
    /** Liest Website-Daten und Front Matter mit dem Dateipfad im Parserfehler. */
    public static function yaml(string $content, string $path = ''): array
    {
        try {
            $value = Yaml::parse($content, Yaml::PARSE_DATETIME | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $error) {
            throw new ConfigurationException("Invalid YAML file: '$path'; " . $error->getMessage(), 0, $error);
        }

        if (!is_array($value)) {
            throw new ConfigurationException("Invalid YAML: $path");
        }

        // Kalenderdaten wie Urlaubsgrenzen bleiben Strings statt Unix-Zeitstempeln.
        array_walk_recursive($value, static function (mixed &$item): void {
            if ($item instanceof DateTimeImmutable) {
                $item = $item->format(match ($item->format('H:i:s.uP')) {
                    '00:00:00.000000+00:00' => 'Y-m-d',
                    default => $item->format('u') === '000000' ? DATE_ATOM : 'Y-m-d\TH:i:s.uP',
                });
            }
        });

        return $value;
    }

    /** Quotiert Stringwerte, damit Jekyll auch Uhrzeiten als Text einliest. */
    public static function emitYaml(array $value): string
    {
        try {
            return Yaml::dump(
                $value,
                inline: 20,
                indent: 2,
                flags: Yaml::DUMP_FORCE_DOUBLE_QUOTES_ON_VALUES | Yaml::DUMP_EXCEPTION_ON_INVALID_TYPE,
            );
        } catch (DumpException $error) {
            throw new StorageException('Cannot encode YAML: ' . $error->getMessage(), 0, $error);
        }
    }

    public static function frontMatter(string $content, string $path): array
    {
        if (!preg_match('/^---\R(.*?)\R---\R?(.*)$/s', $content, $matches)) {
            throw new ValidationException("Front matter missing: $path");
        }

        try {
            $header = self::yaml($matches[1], $path);
        } catch (ConfigurationException $error) {
            throw new ConfigurationException(
                "Fehlerhafter YAML-Header in Datei: $path\n" . $error->getMessage(),
                0,
                $error,
            );
        }

        return [$header, $matches[2]];
    }

    public static function emitFrontMatter(array $header, string $content): string
    {
        return "---\n" . rtrim(self::emitYaml($header)) . "\n---\n" . $content;
    }

    public static function id(string $id): string
    {
        $id = '/' . trim($id, '/');

        return $id === '/' ? '/' : (preg_replace('#/+#', '/', $id) ?? $id);
    }
}
