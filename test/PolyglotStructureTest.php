<?php

declare(strict_types=1);

use FilesystemIterator;
use Leuffen\Shiller\Access\DTO\AccessContext;
use Leuffen\Shiller\Access\Exception\ConflictException;
use Leuffen\Shiller\Access\ShillerRepository;
use Leuffen\Shiller\Access\Storage\NativeSiteStorage;
use Leuffen\Shiller\Access\Exception\StorageException;
use Leuffen\Shiller\Access\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class PolyglotStructureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shiller-structure-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0770, true);
        $this->put('.shiller.yml', "version: 1.0\nadapter: jekyll-polyglot:1.0\nlanguages: [de, en, fr]\ndefault_lang: de\neditable_headers_file: editable-headers.conf.yml\n");
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->dir);
    }

    private function put(string $path, string $content): void
    {
        $file = $this->dir . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0770, true);
        }
        file_put_contents($file, $content);
    }

    // Selbst eine vorhandene Headerdatei aktiviert ohne konfigurierten Pfad keine Felder.
    public function testEditableHeadersAreDisabledWithoutConfiguredFile(): void
    {
        $this->put('index.md', "---\ntitle: Home\n---\nText\n");
        $this->put('editable-headers.conf.yml', "fields:\n  - {name: title, type: string}\n");
        foreach (["version: 1.0\nadapter: jekyll-polyglot:1.0\n", "version: 1.0\nadapter: jekyll-polyglot:1.0\neditable_headers_file: ''\n", "version: 1.0\nadapter: jekyll-polyglot:1.0\neditable_headers_file: null\n"] as $config) {
            $this->put('.shiller.yml', $config);
            self::assertSame([], $this->site()->getPage('/')->getEditableHeaders());
        }
    }

    public function testExactFileLoadSurvivesDuplicateRootPage(): void
    {
        $this->put('index.md', "---\ntitle: Markdown home\n---\nMarkdown\n");
        $this->put('index.html', "---\ntitle: HTML home\n---\nHTML\n");
        $site = $this->site();

        self::assertSame('index.md', $site->getDocumentByPath('index.md')->file?->path);
        self::assertSame('Markdown home', $site->getDocumentByPath('index.md')->header['title']);
        self::assertSame('index.html', $site->getDocumentByPath('index.html')->file?->path);
        self::assertSame('HTML home', $site->getDocumentByPath('index.html')->header['title']);

        try {
            $this->site()->getPage('/');
            self::fail('Ambiguous page-ID lookup was accepted');
        } catch (ConflictException $exception) {
            self::assertStringContainsString('index.md', $exception->getMessage());
            self::assertStringContainsString('index.html', $exception->getMessage());
        }
    }

    public function testLanguageDefaultsToGermanOnly(): void
    {
        $this->put('.shiller.yml', "version: 1.0\nadapter: jekyll-polyglot:1.0\n");
        $config = $this->site()->adapter()->loadConfig();

        self::assertSame(['de'], $config->languages);
        self::assertSame('de', $config->defaultLanguage);
    }

    public function testDefaultLanguageDoesNotDependOnLanguageOrder(): void
    {
        $this->put('.shiller.yml', "version: 1.0\nadapter: jekyll-polyglot:1.0\nlanguages: [en, de]\n");
        $config = $this->site()->adapter()->loadConfig();

        self::assertSame(['en', 'de'], $config->languages);
        self::assertSame('de', $config->defaultLanguage);
    }

    public function testExplicitDefaultLanguageIsPreserved(): void
    {
        $this->put('.shiller.yml', "version: 1.0\nadapter: jekyll-polyglot:1.0\ndefault_lang: en\n");
        $config = $this->site()->adapter()->loadConfig();

        self::assertSame(['en'], $config->languages);
        self::assertSame('en', $config->defaultLanguage);
    }

    public function testProjectConfigurationIsSeparateFromDocumentRoot(): void
    {
        $this->put('docs/index.md', "---\ntitle: Home\n---\nText\n");
        $this->put('docs/.shiller.yml', "adapter: invalid\n");
        $this->put('docs/shiller.yaml', "adapter: invalid\n");
        $site = new ShillerRepository(
            $this->dir . '/docs',
            access: new AccessContext('user'),
            projectRoot: $this->dir,
        );

        self::assertSame(['de', 'en', 'fr'], $site->adapter()->loadConfig()->languages);
        self::assertSame('Home', $site->getPage('/')->header['title']);
    }

    // Header-Konfiguration liegt neben .shiller.yml, während die Seiten unter docs liegen.
    public function testEditableHeadersFileIsRelativeToProjectConfiguration(): void
    {
        $this->put('.shiller.yml', "version: 1.0\nadapter: jekyll-polyglot:1.0\neditable_headers_file: config/headers.yml\n");
        $this->put('config/headers.yml', "fields:\n  - {name: title, type: string}\n");
        $this->put('docs/config/headers.yml', "fields:\n  - {name: wrong, type: string}\n");
        $this->put('docs/index.md', "---\ntitle: Home\n---\nText\n");
        $site = new ShillerRepository($this->dir . '/docs', projectRoot: $this->dir);

        self::assertSame(['title'], array_column($site->getPage('/')->getEditableHeaders(), 'name'));
    }

    private function site(): ShillerRepository
    {
        return new ShillerRepository($this->dir, access: new AccessContext('user'));
    }


    public function testIdentityHeadersAreAllowedWithoutOverridingPolyglotIdentity(): void
    {
        $this->put('magazin/amd.md', "---\npid: legacy-page\nlang: fr\n---\nText\n");
        $this->put('_intl/en/magazin/amd.md', "---\npid: legacy-translation\nlang: de\n---\nText\n");
        $site = $this->site();

        foreach (['de' => 'legacy-page', 'en' => 'legacy-translation'] as $language => $pid) {
            $page = $site->getPage('/magazin/amd', $language);
            self::assertSame('/magazin/amd', $page->id);
            self::assertSame($language, $page->language);
            self::assertSame($pid, $page->header['pid']);
            self::assertSame($language === 'de' ? 'fr' : 'de', $page->header['lang']);
        }
    }

    public function testEditableHeaderFieldErrorsIncludeConfigurationFile(): void
    {
        $this->put('index.md', "---\ntitle: Home\n---\nText\n");
        $this->put('editable-headers.conf.yml', "fields:\n  - name: title\n    type: invalid\n");
        try {
            $this->site()->getPage('/')->getEditableHeaders();
            self::fail('Invalid field type was accepted');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('editable-headers.conf.yml', $exception->getMessage());
            self::assertStringContainsString('fields[0]', $exception->getMessage());
            self::assertStringContainsString('.type', $exception->getMessage());
        }
    }

    public function testEditableHeaderWhenErrorsIncludeConfigurationFile(): void
    {
        $this->put('index.md', "---\ntitle: Home\n---\nText\n");
        $this->put('editable-headers.conf.yml', "fields:\n  - name: title\n    type: string\n    when:\n      include: '~[~'\n");
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('editable-headers.conf.yml: fields[0] (title).when: when.include');
        $this->site()->getPage('/')->getEditableHeaders();
    }

    public function testEditableHeadersAreResolvedPerPolyglotDocument(): void
    {
        $this->put('leistungen.md', "---\ntitle: Leistungen\npublished: false\ncategory: praxis\n---\nText\n");
        $this->put('_intl/en/leistungen.md', "---\ntitle: Services\ncategory: other\n---\nText\n");
        $this->put(
            'editable-headers.conf.yml',
            <<<'YAML'
fields:
  - name: title
    type: string
    label: Titel
    description: Seitentitel
    order: 20
    allowEmpty: false
  - name: published
    type: switch
    label: Veröffentlicht
    default: true
    order: 10
    allowNull: true
  - name: teaser
    type: textarea
    label: Teaser
    default: Hallo
    when:
      include: ['~^leistungen\.md$~']
      on:
        category: [praxis, news]
      not:
        published: true
  - name: hidden
    type: integer
    when:
      exclude: '~^leistungen\.md$~'
YAML,
        );

        $site = $this->site();
        $page = $site->getPage('/leistungen');
        self::assertSame([], $page->getHeaderDefinitions()->fields);
        $fields = $page->getEditableHeaders();
        self::assertSame(['published', 'title', 'teaser'], array_column($fields, 'name'));
        self::assertFalse($fields[0]['value']);
        self::assertTrue($fields[0]['present']);
        self::assertSame('Hallo', $fields[2]['value']);
        self::assertFalse($fields[2]['present']);
        self::assertArrayNotHasKey('teaser', $page->header);
        self::assertSame(['published', 'title', 'hidden'], array_column(
            $site->getPage('/leistungen', 'en')->getEditableHeaders(),
            'name',
        ));
    }

    public function testFirstChildPromotesAllExistingParentLanguagesAndPreservesBytes(): void
    {
        $german = "---\ntitle: Leistungen\ncustom: {nested: yes}\n---\n# Inhalt\n";
        $english = "---\ntitle: Services\n---\n# Body\n";
        $this->put('leistungen.md', $german);
        $this->put('_intl/en/leistungen.html', $english);
        $site = $this->site();
        $parent = $site->getPage('/leistungen');

        $child = $site->createPage('/leistungen/kinder', ['title' => 'Kinder'], 'Text');
        self::assertFileExists($this->dir . '/leistungen.md');
        $child->save();

        self::assertFileDoesNotExist($this->dir . '/leistungen.md');
        self::assertFileDoesNotExist($this->dir . '/_intl/en/leistungen.html');
        self::assertSame($german, file_get_contents($this->dir . '/leistungen/index.md'));
        self::assertSame($english, file_get_contents($this->dir . '/_intl/en/leistungen/index.html'));
        self::assertFileExists($this->dir . '/leistungen/kinder.md');
        self::assertFileDoesNotExist($this->dir . '/_intl/fr/leistungen/index.md');
        self::assertSame('leistungen/index.md', $parent->file?->path);
        self::assertSame('/leistungen/', $parent->getUrl());
        self::assertSame('/leistungen/kinder.html', $child->getUrl());
    }

    public function testRenameMovesCategoriesLanguagesAndCompanionFiles(): void
    {
        $this->put('alt/index.md', "---\ntitle: Alt\n---\nStart\n");
        $this->put('alt/kind.md', "---\ntitle: Kind\n---\nKind\n");
        $this->put('alt/bild.png', "binary\0data");
        $this->put('alt/.hidden', 'kept');
        $this->put('_intl/en/alt/index.md', "---\ntitle: Old\n---\nHome\n");
        $this->put('_intl/en/alt/kind.md', "---\ntitle: Child\n---\nChild\n");
        mkdir($this->dir . '/alt/empty');

        $site = $this->site();
        $root = $site->getPage('/alt');
        $child = $site->getPage('/alt/kind');
        $site->rename('/alt', '/neu');

        self::assertFileDoesNotExist($this->dir . '/alt/index.md');
        self::assertFileExists($this->dir . '/neu/index.md');
        self::assertFileExists($this->dir . '/_intl/en/neu/kind.md');
        self::assertSame("binary\0data", file_get_contents($this->dir . '/neu/bild.png'));
        self::assertSame('kept', file_get_contents($this->dir . '/neu/.hidden'));
        self::assertDirectoryExists($this->dir . '/neu/empty');
        self::assertSame('/neu', $root->id);
        self::assertSame('/neu/kind', $child->id);
        self::assertSame($child, $site->getPage('/neu/kind'));
        self::assertSame('/neu/', $root->getUrl());
    }

    public function testMoveBelowLeafPromotesTargetInAllLanguages(): void
    {
        $this->put('ziel.md', "---\ntitle: Ziel\n---\nZiel\n");
        $this->put('_intl/en/ziel.html', "---\ntitle: Target\n---\nTarget\n");
        $this->put('quelle/index.md', "---\ntitle: Quelle\n---\nQuelle\n");
        $this->put('quelle/kind.md', "---\ntitle: Kind\n---\nKind\n");
        $this->put('_intl/en/quelle/index.md', "---\ntitle: Source\n---\nSource\n");

        $this->site()->rename('/quelle', '/ziel/quelle');

        self::assertFileExists($this->dir . '/ziel/index.md');
        self::assertFileExists($this->dir . '/_intl/en/ziel/index.html');
        self::assertFileExists($this->dir . '/ziel/quelle/kind.md');
        self::assertFileExists($this->dir . '/_intl/en/ziel/quelle/index.md');
        self::assertFileDoesNotExist($this->dir . '/quelle/index.md');
        self::assertFileDoesNotExist($this->dir . '/_intl/fr/ziel/index.md');
    }

    public function testLeafRenameKeepsLanguageVariantsAndRejectsAlternateExtension(): void
    {
        $this->put('seite.md', "---\ntitle: Seite\n---\nText\n");
        $this->put('_intl/en/seite.html', "---\ntitle: Page\n---\nText\n");
        $site = $this->site();
        $site->rename('/seite', '/neu');

        self::assertFileExists($this->dir . '/neu.md');
        self::assertFileExists($this->dir . '/_intl/en/neu.html');
        self::assertFileDoesNotExist($this->dir . '/seite.md');
        self::assertFileDoesNotExist($this->dir . '/_intl/en/seite.html');

        $this->put('anders.html', "---\ntitle: Occupied\n---\nText\n");
        $this->expectException(ConflictException::class);
        $site->rename('/neu', '/anders');
    }

    public function testTwoNewChildrenShareOnePromotion(): void
    {
        $this->put('eltern.md', "---\ntitle: Eltern\n---\nText\n");
        $site = $this->site();
        $first = $site->createPage('/eltern/eins', ['title' => 'Eins'], 'Eins');
        $second = $site->createPage('/eltern/zwei', ['title' => 'Zwei'], 'Zwei');

        $site->saveDocuments([$first, $second]);

        self::assertFileExists($this->dir . '/eltern/index.md');
        self::assertFileExists($this->dir . '/eltern/eins.md');
        self::assertFileExists($this->dir . '/eltern/zwei.md');
        self::assertFileDoesNotExist($this->dir . '/eltern.md');
    }

    public function testUnsavedParentPreventsPromotion(): void
    {
        $original = "---\ntitle: Eltern\n---\nText\n";
        $this->put('eltern.md', $original);
        $site = $this->site();
        $parent = $site->getPage('/eltern');
        $parent->header['title'] = 'Ungespeichert';
        $child = $site->createPage('/eltern/kind', ['title' => 'Kind']);

        try {
            $child->save();
            self::fail('Expected an unsaved parent conflict');
        } catch (ConflictException) {
            self::assertSame($original, file_get_contents($this->dir . '/eltern.md'));
            self::assertFileDoesNotExist($this->dir . '/eltern/kind.md');
        }
    }

    public function testOccupiedTargetAndUnsavedDocumentsLeaveSourcesUntouched(): void
    {
        $source = "---\ntitle: Original\n---\nText\n";
        $this->put('quelle.md', $source);
        $this->put('_intl/en/ziel.md', "---\ntitle: Belegt\n---\nText\n");
        $site = $this->site();

        try {
            $site->rename('/quelle', '/ziel');
            self::fail('Expected a target conflict');
        } catch (ConflictException) {
            self::assertSame($source, file_get_contents($this->dir . '/quelle.md'));
            self::assertFileDoesNotExist($this->dir . '/ziel.md');
        }

        $page = $site->getPage('/quelle');
        $page->header['title'] = 'Ungespeichert';
        $this->expectException(ConflictException::class);
        $site->rename('/quelle', '/anders');
    }

    public function testInvalidTreeDestinationsAndSymbolicLinksAreRejected(): void
    {
        $this->put('baum/index.md', "---\ntitle: Baum\n---\nText\n");
        $site = $this->site();
        foreach (['/baum/kind', '/../fremd', '/en/fremd'] as $target) {
            try {
                $site->rename('/baum', $target);
                self::fail("Invalid target was accepted: $target");
            } catch (ValidationException) {
                self::assertFileExists($this->dir . '/baum/index.md');
            }
        }

        symlink($this->dir . '/.shiller.yml', $this->dir . '/baum/link');
        $this->expectException(ValidationException::class);
        $site->rename('/baum', '/neu');
    }

    public function testBatchFailureRestoresMovedFile(): void
    {
        $this->put('quelle.md', 'original');
        mkdir($this->dir . '/cannot-write');
        $storage = new NativeSiteStorage($this->dir);

        try {
            $storage->moveBatch(
                ['quelle.md' => 'ziel.md'],
                ['cannot-write' => 'invalid'],
            );
            self::fail('Expected a batch failure');
        } catch (StorageException) {
            self::assertSame('original', file_get_contents($this->dir . '/quelle.md'));
            self::assertFileDoesNotExist($this->dir . '/ziel.md');
        }
    }
}
