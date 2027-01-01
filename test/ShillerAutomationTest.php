<?php

declare(strict_types=1);

use Leuffen\Shiller\Access\Helper\Codec;
use Leuffen\Shiller\Automation\ShillerAutomation;
use Leuffen\Shiller\Automation\ShillerAutomationFactory;
use Leuffen\Shiller\Automation\ShillerCli;
use PHPUnit\Framework\TestCase;

final class ShillerAutomationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shiller-automation-' . bin2hex(random_bytes(6));
        phore_dir($this->dir . '/site')->mkdir();
        phore_dir($this->dir . '/tpl/_root/docs/_includes')->mkdir();
        phore_dir($this->dir . '/tpl/pages')->mkdir();
        phore_dir($this->dir . '/tpl/instructions')->mkdir();
    }

    protected function tearDown(): void
    {
        phore_dir($this->dir)->rmDir(true);
    }

    public function testAdaptSkillPreservesGoodCopyAndPlausiblyAdaptsForeignFacts(): void
    {
        $skill = phore_file(__DIR__ . '/../resources/skills/adapt-content/SKILL.md')->get_contents();

        self::assertStringContainsString('Preserve good existing wording', $skill);
        self::assertStringContainsString('Never preserve foreign or demo facts', $skill);
        self::assertStringContainsString('Adapt foreign demo copy into plausible project copy', $skill);
        self::assertStringContainsString('Do not emit placeholders', $skill);
        self::assertMatchesRegularExpression('/must not\s+abort or skip the adaptation/', $skill);
        self::assertStringContainsString('Use the smallest justified text diff', $skill);
        self::assertStringContainsString('Do not weaken calls to action', $skill);
    }

    public function testIndividualFileAdaptUsesLowReasoning(): void
    {
        $reflection = new ReflectionClass(Leuffen\Shiller\Automation\ShillerContentAction::class);
        $source = phore_file(__DIR__ . '/../src/Automation/ShillerContentAction.php')->get_contents();

        self::assertSame('low', $reflection->getConstant('FILE_REASONING_EFFORT'));
        self::assertStringContainsString(
            "options: ['reasoning' => ['effort' => self::FILE_REASONING_EFFORT]]",
            $source,
        );
    }

    public function testAdaptReportsFileErrorsWithoutRemovingBatchContinuation(): void
    {
        $source = phore_file(__DIR__ . '/../src/Automation/ShillerContentAction.php')->get_contents();

        self::assertStringContainsString("fwrite(STDERR, \$message . PHP_EOL);", $source);
        self::assertMatchesRegularExpression('/fwrite\\(STDERR, \\$message \\. PHP_EOL\\);\\s+continue;/', $source);
    }

    public function testAdaptAcceptsPositionalSelectors(): void
    {
        $parameters = (new ReflectionMethod(ShillerCli::class, 'adapt'))->getParameters();

        self::assertSame('argv', $parameters[0]->getName());
        self::assertSame('array', (string) $parameters[0]->getType());
        self::assertSame('select', $parameters[1]->getName());
    }

    public function testInitKeepsMarkdownMetadataAndStripsWrappedIncludeHeader(): void
    {
        phore_file($this->dir . '/tpl/_root/docs/_includes/nav.html')->set_contents('default');
        phore_file($this->dir . '/tpl/pages/index.seem1.md')->set_contents("---\nshiller:\n  tags: [seem1]\n  target: index.md\nlayout: website\n---\nStart\n");
        phore_file($this->dir . '/tpl/pages/nav.html.template')->set_contents("---\nshiller:\n  tags: [seem1]\n  target: _includes/nav.html\n---\n<nav>Variante</nav>\n");

        $written = (new ShillerAutomation($this->dir . '/site', $this->dir . '/tpl'))->init(['seem1']);

        self::assertContains('docs/index.md', $written);
        self::assertSame(
            "<nav>Variante</nav>\n",
            phore_file($this->dir . '/site/docs/_includes/nav.html')->get_contents(),
        );
        $page = phore_file($this->dir . '/site/docs/index.md')->get_contents();
        self::assertStringContainsString('shiller:', $page);
        self::assertStringContainsString('source: pages/index.seem1.md', $page);
        self::assertStringNotContainsString('instructions:', $page);
        self::assertStringContainsString('layout: website', $page);
        self::assertFalse(phore_uri($this->dir . '/site/docs/_includes/nav.html.template')->exists());
        self::assertFalse(phore_uri($this->dir . '/site/pages/local.md')->exists());
    }

    public function testConflictingVariantsDoNotWriteAnything(): void
    {
        phore_file($this->dir . '/tpl/_root/base.txt')->set_contents('basis');
        foreach (['a', 'b'] as $tag) {
            phore_file($this->dir . "/tpl/pages/$tag.html.template")
                ->set_contents("---\nshiller:\n  tags: [$tag]\n  target: index.html\n---\n$tag\n");
        }

        $this->expectException(RuntimeException::class);
        try {
            (new ShillerAutomation($this->dir . '/site', $this->dir . '/tpl'))->init(['a', 'b']);
        } finally {
            self::assertFalse(phore_uri($this->dir . '/site/base.txt')->exists());
            self::assertFalse(phore_uri($this->dir . '/site/docs/index.html')->exists());
        }
    }

    public function testFactoryResolvesConfigurationFromStartDirectory(): void
    {
        $template = $this->dir . '/site/node_modules/@leuffen/themejs2/_tpl';
        phore_dir($template . '/_root/docs')->mkdir();
        phore_file($this->dir . '/site/.shiller.yml')
            ->set_contents("version: 1.0\nadapter: jekyll-polyglot:1.0\ndoc_root: docs\ntemplate_dir: node_modules/@leuffen/themejs2/_tpl\n");
        phore_file($template . '/index.raven.md')->set_contents(
            "---\nshiller:\n  tags: [raven]\n  target: index.md\n---\nRaven\n",
        );

        $automation = (new ShillerAutomationFactory($this->dir . '/site'))->create();
        $written = $automation->install(['raven']);

        self::assertContains('docs/index.md', $written);
        self::assertStringContainsString(
            'Raven',
            phore_file($this->dir . '/site/docs/index.md')->get_contents(),
        );
    }

    public function testContentActionKeepsProjectRootSeparateFromDocumentRoot(): void
    {
        phore_dir($this->dir . '/site/docs')->mkdir();
        phore_dir($this->dir . '/site/skills/demo')->mkdir();
        phore_file($this->dir . '/site/skills/demo/SKILL.md')->set_contents(
            "---\nname: demo\ndescription: Demo\n---\n# Demo\n",
        );
        phore_dir($this->dir . '/site/.shiller-context.d')->mkdir();
        phore_file($this->dir . '/site/.shiller-context.d/project.md')->set_contents('# Projekt');
        phore_file($this->dir . '/site/.shiller.yml')->set_contents(
            "version: 1.0\nadapter: jekyll-polyglot:1.0\ntemplate_dir: ../tpl\nskills_dir: skills\n",
        );

        $action = (new ShillerAutomationFactory($this->dir . '/site'))->createContentAction();
        $projectRoot = (new ReflectionProperty($action, 'projectRoot'))->getValue($action);

        self::assertSame($this->dir . '/site', (string) $projectRoot);
    }

    public function testFactoryAllowsConfiguredTemplateOutsideProjectRoot(): void
    {
        phore_file($this->dir . '/site/.shiller.yml')->set_contents("version: 1.0\nadapter: jekyll-polyglot:1.0\ntemplate_dir: ../tpl\n");
        phore_file($this->dir . '/tpl/pages/outside.md')->set_contents(
            "---\nshiller:\n  tags: [outside]\n  target: index.md\n---\nOutside\n",
        );

        $automation = (new ShillerAutomationFactory($this->dir . '/site'))->create();
        $written = $automation->install(['outside']);

        self::assertContains('docs/index.md', $written);
        self::assertStringContainsString(
            'Outside',
            phore_file($this->dir . '/site/docs/index.md')->get_contents(),
        );
    }

    public function testCliInitializesFromTemplateDirectory(): void
    {
        phore_file($this->dir . '/tpl/_root/docs/index.md')->set_contents('Start');
        $command = escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(__DIR__ . '/../bin/shiller')
            . ' init --root ' . escapeshellarg($this->dir . '/site/docs')
            . ' --template-dir ' . escapeshellarg($this->dir . '/tpl');

        exec($command . ' 2>&1', $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringContainsString('source: _root/docs/index.md', phore_file($this->dir . '/site/docs/index.md')->get_contents());
    }

    public function testThemeJs2PackageConfigSupportsInitAndLaterInstall(): void
    {
        $template = $this->dir . '/site/node_modules/@leuffen/themejs2/_tpl';
        phore_dir($template . '/_root/docs')->mkdir();
        phore_file($this->dir . '/site/.shiller.yml')
            ->set_contents("version: 1.0\nadapter: jekyll-polyglot:1.0\ndoc_root: docs\ntemplate_dir: node_modules/@leuffen/themejs2/_tpl\n");
        phore_file($template . '/index.raven.md')->set_contents(
            "---\nshiller:\n  tags: [raven]\n  target: index.md\nlayout: website\n---\nRaven\n",
        );

        $baseCommand = escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(__DIR__ . '/../bin/shiller');
        $previousDirectory = getcwd();
        self::assertNotFalse($previousDirectory);
        chdir($this->dir . '/site');
        try {
            // Ohne --root waehlt die CLI docs und liest die Konfiguration aus dem Projekt-Root.
            exec($baseCommand . ' init --template-dir ./node_modules/@leuffen/themejs2/_tpl --tags raven 2>&1', $output, $status);
            self::assertSame(0, $status, implode("\n", $output));
            self::assertTrue(phore_uri($this->dir . '/site/.shiller.yml')->isFile());
            self::assertStringContainsString(
                'shiller:',
                phore_file($this->dir . '/site/docs/index.md')->get_contents(),
            );

            phore_file($this->dir . '/site/docs/index.md')->set_contents('old');
            $output = [];
            exec($baseCommand . ' install --tags raven 2>&1', $output, $status);
            self::assertSame(0, $status, implode("\n", $output));
            self::assertStringContainsString(
                'Raven',
                phore_file($this->dir . '/site/docs/index.md')->get_contents(),
            );
        } finally {
            chdir($previousDirectory);
        }
    }

    public function testExplicitDocumentRootMapsBaseFilesAndTargets(): void
    {
        phore_file($this->dir . '/tpl/_root/package.json')->set_contents('{}');
        phore_file($this->dir . '/site/.shiller.yml')->set_contents("version: 1.0\nadapter: jekyll-polyglot:1.0\ndoc_root: public\ntemplate_dir: ../tpl\n");
        phore_file($this->dir . '/tpl/index.raven.md')->set_contents(
            "---\nshiller:\n  tags: [raven]\n  target: index.md\n---\nRaven\n",
        );

        $command = escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(__DIR__ . '/../bin/shiller')
            . ' init --root ' . escapeshellarg($this->dir . '/site/public')
            . ' --template-dir ' . escapeshellarg($this->dir . '/tpl')
            . ' --tags raven';

        exec($command . ' 2>&1', $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertTrue(phore_uri($this->dir . '/site/package.json')->isFile());
        self::assertTrue(phore_uri($this->dir . '/site/.shiller.yml')->isFile());
        self::assertStringContainsString(
            'Raven',
            phore_file($this->dir . '/site/public/index.md')->get_contents(),
        );
        self::assertFalse(phore_uri($this->dir . '/site/docs/index.md')->exists());

        phore_file($this->dir . '/site/public/index.md')->set_contents('old');
        $output = [];
        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/shiller')
                . ' install --root ' . escapeshellarg($this->dir . '/site/public')
                . ' --tags raven 2>&1',
            $output,
            $status,
        );
        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringContainsString(
            'Raven',
            phore_file($this->dir . '/site/public/index.md')->get_contents(),
        );
    }
    public function testRevertRestoresVariantAndDataOriginals(): void
    {
        phore_dir($this->dir . '/site/docs/_data')->mkdir();
        phore_file($this->dir . '/tpl/_root/docs/_data/general.yml')->mkdir()->set_contents("name: Original\n");
        phore_file($this->dir . '/tpl/pages/index.raven.md')->set_contents(
            "---\nshiller:\n  tags: [raven]\n  target: index.md\n---\nOriginal page\n",
        );

        $automation = new ShillerAutomation($this->dir . '/site', $this->dir . '/tpl');
        $automation->init(['raven']);

        $pageFile = phore_file($this->dir . '/site/docs/index.md');
        $pageFile->set_contents(str_replace('Original page', 'AI page', $pageFile->get_contents()));
        phore_file($this->dir . '/site/docs/_data/general.yml')->set_contents('name: AI');

        $restored = $automation->revert(['index.md', '_data/*.yml']);

        self::assertContains('docs/index.md', $restored);
        self::assertContains('docs/_data/general.yml', $restored);
        self::assertStringContainsString('Original page', phore_file($this->dir . '/site/docs/index.md')->get_contents());
        self::assertSame("name: Original\n", phore_file($this->dir . '/site/docs/_data/general.yml')->get_contents());
    }

    public function testCliRevertRestoresSelectedFile(): void
    {
        phore_file($this->dir . '/site/.shiller.yml')->set_contents("version: 1.0\nadapter: jekyll-polyglot:1.0\ndoc_root: docs\ntemplate_dir: ../tpl\n");
        phore_file($this->dir . '/tpl/_root/docs/_data/general.yml')->mkdir()->set_contents("name: Original\n");

        $baseCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/shiller');
        exec(
            $baseCommand
                . ' init --root ' . escapeshellarg($this->dir . '/site/docs')
                . ' --template-dir ' . escapeshellarg($this->dir . '/tpl')
                . ' 2>&1',
            $output,
            $status,
        );
        self::assertSame(0, $status, implode("\n", $output));

        phore_file($this->dir . '/site/docs/_data/general.yml')->set_contents('name: AI');
        $output = [];
        exec(
            $baseCommand
                . ' revert --root ' . escapeshellarg($this->dir . '/site/docs')
                . ' ' . escapeshellarg('_data/general.yml')
                . ' 2>&1',
            $output,
            $status,
        );

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame("name: Original\n", phore_file($this->dir . '/site/docs/_data/general.yml')->get_contents());
    }

    public function testCliInitRunsConfiguredHooksAroundTemplateCopy(): void
    {
        $template = $this->dir . '/site/node_modules/@leuffen/themejs2/_tpl';
        phore_dir($this->dir . '/site/docs')->mkdir();
        phore_dir($template . '/_root/docs')->mkdir();
        phore_file($template . '/_root/docs/copied.txt')->set_contents('copied');

        $before = $this->dir . '/site/before.txt';
        $after = $this->dir . '/site/after.txt';
        $php = escapeshellarg(PHP_BINARY);
        $config = [
            'version' => '1.0',
            'adapter' => 'jekyll-polyglot:1.0',
            'doc_root' => 'docs',
            'template_dir' => 'node_modules/@leuffen/themejs2/_tpl',
            'hooks' => [
                'init' => [
                    'before' => [
                        $php . ' -r ' . escapeshellarg(
                            "file_put_contents(" . var_export($before, true) . ", 'before');",
                        ),
                    ],
                    'after' => [
                        $php . ' -r ' . escapeshellarg(
                            "if (!file_exists(" . var_export($this->dir . '/site/docs/copied.txt', true)
                            . ")) { exit(9); } file_put_contents(" . var_export($after, true) . ", 'after');",
                        ),
                    ],
                ],
            ],
        ];
        phore_file($this->dir . '/site/.shiller.yml')->set_contents(Codec::emitYaml($config));

        $previousDirectory = getcwd();
        self::assertNotFalse($previousDirectory);
        chdir($this->dir . '/site');
        try {
            $command = escapeshellarg(PHP_BINARY)
                . ' ' . escapeshellarg(__DIR__ . '/../bin/shiller')
                . ' init';
            exec($command . ' 2>&1', $output, $status);
        } finally {
            chdir($previousDirectory);
        }

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame('before', phore_file($before)->get_contents());
        self::assertSame('after', phore_file($after)->get_contents());
    }

}
