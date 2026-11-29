<?php

declare(strict_types=1);

namespace Leuffen\Shiller\Access\Adapter;

use Leuffen\Shiller\Access\Helper\Codec;
use Leuffen\Shiller\Access\DTO\Document;
use Leuffen\Shiller\Access\DTO\FileEntry;
use Leuffen\Shiller\Access\Info\FileKind;
use Leuffen\Shiller\Access\Exception\ValidationException;
use Leuffen\Shiller\Access\DTO\PageTree;
use Leuffen\Shiller\Access\DTO\ShillerTreeData;
use Leuffen\Shiller\Access\DTO\SiteConfig;
use Leuffen\Shiller\Access\Storage\SiteStorage;
use Leuffen\Shiller\Access\Info\TranslationInfo;
use Leuffen\Shiller\Access\DTO\TreeNode;
use Leuffen\Shiller\Access\Exception\UnsupportedOperationException;
use Leuffen\Shiller\Access\Exception\UrlNotResolvableException;

abstract class AbstractJekyllAdapter implements Adapter
{
    protected ?SiteStorage $storage = null;
    // Projektdateien werden relativ zur .shiller.yml statt zum Document Root gelesen.
    protected ?SiteStorage $projectStorage = null;

    private bool $bound = false;
    protected array $projectConfig = [];

    public function bind(SiteStorage $storage, array $projectConfig = [], ?SiteStorage $projectStorage = null): void
    {
        if ($this->bound) {
            throw new \LogicException('Adapter already bound');
        }

        $this->storage = $storage;
        $this->projectStorage = $projectStorage ?? $storage;
        $this->projectConfig = $projectConfig;
        $this->bound = true;
    }

    protected function s(): SiteStorage
    {
        return $this->storage ?? throw new \LogicException('Adapter not bound');
    }

    protected function all(string $path = ''): array
    {
        $files = [];

        foreach ($this->s()->list($path) as $entry) {
            $entryPath = ($path === '' ? '' : $path . '/') . $entry['name'];
            if (str_starts_with($entry['name'], '.')) {
                continue;
            }

            if ($entry['type'] === 'directory') {
                $files = array_merge($files, $this->all($entryPath));
            } else {
                $files[] = $entryPath;
            }
        }

        return $files;
    }

    protected function readDoc(string $id, string $language, string $path, bool $root): Document
    {
        [$header, $content] = Codec::frontMatter($this->s()->read($path), $path);

        return new Document(
            $id,
            $language,
            $root,
            new FileEntry($path, FileKind::page),
            $header,
            $content,
            [],
            true,
        );
    }

    protected function nodeTree(
        array $groups,
        string $rootId,
        SiteConfig $config,
        array $metadata = [],
    ): PageTree {
        $nodes = [
            '/' => [
                'children' => [],
                'translations' => [],
                'labels' => [],
                'metadata' => $metadata['/'] ?? [],
            ],
        ];

        // Erst die flache ID-Menge in eine vollständige Eltern-Kind-Struktur überführen.
        foreach ($groups as $id => $languages) {
            $parts = $id === '/' ? [] : explode('/', trim($id, '/'));
            $current = '';

            foreach ($parts as $part) {
                $parent = $current === '' ? '/' : $current;
                $current .= '/' . $part;

                $nodes[$current] ??= [
                    'children' => [],
                    'translations' => [],
                    'labels' => [],
                    'metadata' => $metadata[$current] ?? [],
                ];
                $nodes[$parent] ??= [
                    'children' => [],
                    'translations' => [],
                    'labels' => [],
                    'metadata' => $metadata[$parent] ?? [],
                ];

                if (!in_array($current, $nodes[$parent]['children'], true)) {
                    $nodes[$parent]['children'][] = $current;
                }
            }

            $nodes[$id]['translations'] = $languages;
            foreach ($languages as $documentData) {
                $nodes[$id]['labels'][] = $documentData['title'] ?? basename($id);
            }
        }

        // Danach rekursiv die öffentliche TreeNode-Projektion samt Sprachstatus aufbauen.
        $build = function (string $id) use (&$build, &$nodes, $config): TreeNode {
            $node = $nodes[$id] ?? [
                'children' => [],
                'translations' => [],
                'labels' => [],
                'metadata' => [],
            ];
            sort($node['children']);

            $translations = [];
            $file = null;
            $document = null;

            foreach ($config->languages as $language) {
                $translation = $node['translations'][$language] ?? null;
                $path = $translation['path'] ?? $this->getSourcePath($id, $language);
                $exists = $translation !== null;

                $translations[$language] = new TranslationInfo(
                    $language,
                    $path,
                    $exists,
                    $language === $config->defaultLanguage,
                    $exists ? (bool) ($translation['published'] ?? true) : null,
                );

                if ($file === null && $exists) {
                    $file = new FileEntry($path, FileKind::page);

                    try {
                        $document = $this->load($id, $language);
                    } catch (\Throwable) {
                        // Baumaufbau bleibt auch bei einer nicht ladbaren bevorzugten Variante möglich.
                    }
                }
            }

            $children = array_map($build, $node['children']);
            $label = $node['labels'][0] ?? ($id === '/' ? '/' : basename($id));
            $kind = $file ? FileKind::page : FileKind::directory;

            return new TreeNode(
                $id,
                $label,
                $children,
                new ShillerTreeData(
                    null,
                    $kind,
                    $file,
                    $node['metadata'],
                    $translations,
                    !empty($children),
                    true,
                ),
                $document,
            );
        };

        return new PageTree($build($rootId));
    }

    public function getEffectiveHeader(Document $document): array
    {
        return $document->header;
    }

    public function getEditableHeaders(Document $document): array
    {
        return [];
    }

    public function getUrl(Document $document, bool $absolute = false): string
    {
        $url = $document->header['permalink'] ?? null;
        if (!is_string($url) || $url === '') {
            $url = $document->id === '/' ? '/' : $document->id . '.html';
        }

        $config = $this->loadConfig();
        if ($document->language !== $config->defaultLanguage) {
            $url = '/' . $document->language . ($url === '/' ? '' : $url);
        }

        $url = '/' . ltrim($url, '/');

        return $absolute && $config->url !== ''
            ? rtrim($config->url, '/') . $url
            : $url;
    }

    /**
     * Resolves a saved public URL to its actual Markdown or HTML source.
     *
     * Uses each adapter's getUrl() output, including explicit permalinks and
     * language routes. Directory routes also accept their index.html form.
     * A configured Polyglot language without a saved translation may resolve
     * to the default-language source; the returned document keeps its language.
     * Unsaved documents, published:false pages and internal templates are excluded.
     * This read-only lookup neither creates files nor guesses IDs from URL slugs.
     *
     * @param string $url Absolute URL or site-relative path; authority, query and fragment are ignored.
     * @return Document The unique saved source document for the requested route.
     * @throws UrlNotResolvableException If the URL is invalid, unknown or ambiguous.
     * @throws \Leuffen\Shiller\Access\Exception\ShillerException If a source or its configuration cannot be read.
     * @example $document = $adapter->getDocumentByUrl('https://example.org/en/angebot/');
     * @see Adapter::getUrl()
     * @see \Leuffen\Shiller\Access\ShillerRepository::getDocumentByUrl()
     */
    public function getDocumentByUrl(string $url): Document
    {
        // Nur URL-Pfade normalisieren; kodierte Separatoren dürfen keine andere Quelle wählen.
        $normalize = static function (string $value): ?string {
            if ($value === '' || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                return null;
            }
            $parts = parse_url($value);
            if (
                $parts === false
                || (!isset($parts['path']) && !isset($parts['host']))
                || (isset($parts['scheme']) && !isset($parts['host']))
            ) {
                return null;
            }
            $path = $parts['path'] ?? '/';
            if (preg_match('/%(?![0-9a-f]{2})|%(?:2f|5c)/i', $path)) {
                return null;
            }
            $path = '/' . ltrim(rawurldecode($path), '/');
            if (
                preg_match('/[\x00-\x1f\x7f]/', $path)
                || str_contains($path, '\\')
                || preg_match('~(^|/)\.\.?(/|$)~', $path)
            ) {
                return null;
            }
            return $path;
        };
        $path = $normalize($url);
        if ($path === null) {
            throw new UrlNotResolvableException('Invalid URL path for document lookup');
        }
        $matchesRoute = static function (string $route, bool $directory) use ($path): bool {
            if ($path === $route) {
                return true;
            }
            $directoryPath = rtrim($route, '/') . '/';
            return $directory && in_array(
                $path,
                [$directoryPath, rtrim($directoryPath, '/'), $directoryPath . 'index.html'],
                true,
            );
        };
        $config = $this->loadConfig();
        $language = $config->defaultLanguage;
        foreach ($config->languages as $candidate) {
            if (
                $candidate !== $config->defaultLanguage
                && ($path === '/' . $candidate || str_starts_with($path, '/' . $candidate . '/'))
            ) {
                $language = $candidate;
                break;
            }
        }

        // Der gespeicherte Sourcebestand liefert die Routen, nicht der URL-Slug.
        $matches = [];
        $fallbacks = [];
        foreach ($this->all() as $source) {
            if (!preg_match('/\.(md|html)$/D', $source)) {
                continue;
            }
            try {
                $reference = $this->resolveDocumentPath($source);
                if (preg_match('~(^|/)[_.]~', $reference->id)) {
                    continue;
                }
                $document = $this->readDoc(
                    $reference->id,
                    $reference->language,
                    $source,
                    $reference->language === $config->defaultLanguage,
                );
            } catch (ValidationException) {
                // Statische Dateien ohne Front Matter und interne Dateien sind keine Seiten.
                continue;
            }
            if (($document->header['published'] ?? true) === false) {
                continue;
            }
            $route = $normalize($this->getUrl($document));
            if ($route === null) {
                continue;
            }
            $directory = str_ends_with($route, '/') || ($document->header['permalink'] ?? null) === '/';
            if ($matchesRoute($route, $directory)) {
                $matches[$source] = $reference;
            }

            // Nur eindeutig fehlende Polyglot-Übersetzungen verwenden die reale Standardsprache.
            if (
                $this instanceof JekyllPolyglotAdapterV1_0
                && $language !== $config->defaultLanguage
                && $document->language === $config->defaultLanguage
                && $matchesRoute('/' . $language . $route, $directory)
                && !$this->s()->exists($this->getSourcePath($document->id, $language))
            ) {
                $fallbacks[$source] = $reference;
            }
        }
        $matches += $fallbacks;
        if (count($matches) !== 1) {
            $reason = $matches ? 'Ambiguous URL' : 'URL not resolvable';
            throw new UrlNotResolvableException("$reason: $path");
        }
        $reference = reset($matches);
        return $this->load($reference->id, $reference->language);
    }

    public function delete(Document $document): void
    {
        throw new UnsupportedOperationException('Delete is not supported by this adapter');
    }

    public function rename(string $id, string $newId): void
    {
        throw new UnsupportedOperationException('Rename is not supported by this adapter');
    }
}
