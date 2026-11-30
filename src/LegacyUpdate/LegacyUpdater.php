<?php

declare(strict_types=1);

namespace Leuffen\Shiller\LegacyUpdate;

use Phore\FileSystem\Exception\FilesystemException;
use Leuffen\Shiller\Access\Helper\Codec;

/** Initialisiert ausgecheckte ThemeJS1-Projekte für den Shiller-Zugriff. */
final class LegacyUpdater
{
    /**
     * Kopiert fehlende Standardvorlagen, wenn .shiller.yml oder deren Version fehlt.
     * Unversionierte Konfigurationen werden durch die unveränderte Vorlage ersetzt.
     * Andere vorhandene Dateien werden nie überschrieben; .shiller.yml wird zuletzt geschrieben.
     * Es werden keine Website-Dateien oder alten Kontextdateien verändert.
     *
     * @param string $projectRoot Bereits ausgecheckte Website-Projektwurzel.
     * @return bool true bei Initialisierung oder Migration, false bei vorhandener Version.
     * @throws FilesystemException Bei ungültigen Pfaden oder Dateisystemfehlern.
     * @see \Leuffen\Shiller\Access\ShillerRepository
     * @example $initialized = (new LegacyUpdater())->update('/srv/site');
     */
    public function update(string $projectRoot): bool
    {
        $path = (string) phore_uri($projectRoot)->abs();
        $root = phore_dir($path, ['rootDir' => $path])->assertDirectory()->assertReadable();
        $config = $root->withSubPath('.shiller.yml')->asFile();
        // Nur versionierte Konfigurationen gelten als bereits initialisiert.
        if ($config->exists()) {
            $current = $config->assertFile()->assertReadable()->get_contents();
            $existing = trim($current) === '' ? [] : Codec::yaml($current, (string) $config);
            if (array_key_exists('version', $existing)) {
                return false;
            }
        }

        $templatePath = __DIR__ . '/_tpl';
        $template = phore_dir($templatePath, ['rootDir' => $templatePath])->assertDirectory()->assertReadable();
        $content = $template->withSubPath('.shiller.yml')->asFile()->get_contents();

        // Nur neue Verzeichnisse erhalten 0777; die ursprüngliche umask wird auch bei Fehlern wiederhergestellt.
        $previousUmask = umask(0);
        try {
            // Vorhandene Vorlagendateien und ihre Rechte bleiben unverändert.
            foreach ($template->listFiles(recursive: true, sort: 'path') as $source) {
                $relative = (string) $source->getRelPath($template);
                if ($relative === '.shiller.yml') {
                    continue;
                }

                $target = $root->withSubPath($relative)->asFile();
                if ($target->exists()) {
                    $target->assertFile()->assertReadable();
                    continue;
                }

                $target->mkdir(0777)->set_contents($source->get_contents());
                $this->ensureFilePermissions($target);
            }

            // Erst nach erfolgreichem Kopieren die Initialisierung mit den gewünschten Dateirechten markieren.
            if ($config->exists()) {
                $config->assertWritable();
            }
            $config->set_contents($content);
            $this->ensureFilePermissions($config);
        } finally {
            umask($previousUmask);
        }

        return true;
    }

    private function ensureFilePermissions(\Phore\FileSystem\PhoreFile $file): void
    {
        // Fremde, aber beschreibbare Dateien werden ohne chmod aktualisiert.
        if (!$file->isOwnedBy()) {
            return;
        }
        // fstat liest die aktuellen Rechte ohne veralteten PHP-Stat-Cache.
        $stream = $file->fopen('r');
        try {
            $mode = $stream->fstat()['mode'] & 07777;
        } finally {
            $stream->close();
        }
        if ($mode !== 0666) {
            $file->chmod(0666);
        }
    }
}
