<?php

declare(strict_types=1);

use Leuffen\Shiller\Access\ShillerRepository;
use Leuffen\Shiller\Ai\ShillerAiContextFactory;
use Phore\AiHarness\Client\OpenAI\OpenAiPromptTypeConverter;
use Phore\AiHarness\FileSystem\AiFileSystem;
use Phore\AiHarness\AiContext;
use Phore\AiHarness\FileSystem\AiFileSystemToolSet;
use Phore\AiHarness\FileSystem\FileSystemPolicy;
use Phore\AiHarness\PromptType\FilePrompt;
use Phore\AiHarness\PromptType\PromptType;
use PHPUnit\Framework\TestCase;

final class ShillerAiContextFactoryTest extends TestCase
{
    public function testRepositoryRegistersResourcesWithoutGrantingWebsiteAccess(): void
    {
        $root = sys_get_temp_dir() . '/shiller-context-' . bin2hex(random_bytes(6));
        phore_dir($root . '/docs')->mkdir();
        phore_dir($root . '/skills/theme')->mkdir();
        phore_dir($root . '/templates')->mkdir();
        phore_dir($root . '/facts')->mkdir();
        try {
            phore_file($root . '/.shiller.yml')->set_contents(
                "version: 1.0\nadapter: jekyll-polyglot:1.0\nskills_dir: skills\n"
                . "context_files: [brain.md, facts/brain.md]\nuser_rules_file: rules.md\ntemplate_dir: templates\n"
                . "onsite_editor:\n  instruction_file: instructions.md\n"
                . "ai:\n  web_access: true\n  model: gpt-5-nano\n",
            );
            phore_file($root . '/skills/theme/SKILL.md')->set_contents(
                "---\nname: theme\ndescription: Website editing\n---\n# Rules\n",
            );
            phore_file($root . '/docs/index.md')->set_contents('Original');
            phore_file($root . '/brain.md')->set_contents('Project facts');
            phore_file($root . '/facts/brain.md')->set_contents('Additional facts');
            phore_file($root . '/templates/index.md')->set_contents('Mock template');
            phore_file($root . '/rules.md')->set_contents('User preferences');
            phore_file($root . '/instructions.md')->set_contents('Developer instructions');

            $site = new ShillerRepository($root . '/docs', projectRoot: $root);
            $original = new AiContext(options: ['model' => 'gpt-5-mini']);
            $configured = $site->configureAiHarness($original);

            self::assertSame($original, $configured);

            // Den vorbereiteten Kontext ohne Provider-Aufruf in echte Request-Felder umwandeln.
            $prepared = (new ReflectionProperty(AiContext::class, 'prompts'))->getValue($configured);
            $payload = (new OpenAiPromptTypeConverter())->convert(array_values(array_filter(
                $prepared,
                static fn($item): bool => $item instanceof PromptType,
            )));
            $developerMessages = array_values(array_filter(
                $payload['input'],
                static fn(array $item): bool => ($item['role'] ?? null) === 'developer',
            ));
            $userMessages = array_values(array_filter(
                $payload['input'],
                static fn(array $item): bool => ($item['role'] ?? null) === 'user',
            ));
            self::assertCount(2, $developerMessages);
            self::assertStringContainsString('Developer instructions', json_encode($developerMessages, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('Project facts', json_encode($developerMessages, JSON_THROW_ON_ERROR));
            self::assertStringContainsString('User preferences', json_encode($userMessages, JSON_THROW_ON_ERROR));
            self::assertStringContainsString(hash('sha256', 'User preferences'), json_encode($userMessages, JSON_THROW_ON_ERROR));
            self::assertStringContainsString('YAML/front matter', json_encode($developerMessages, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            self::assertStringContainsString('shiller.writeDeny', json_encode($developerMessages, JSON_THROW_ON_ERROR));
            self::assertStringContainsString('shiller.protectedWrites', json_encode($developerMessages, JSON_THROW_ON_ERROR));
            self::assertSame(
                'shiller.writeDeny: '
                . json_encode($site->getAiResourceWriteIgnore(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                . "\nshiller.protectedWrites: false",
                $payload['instructions'],
            );
            self::assertStringNotContainsString('YAML/front matter', $payload['instructions']);
            self::assertStringNotContainsString('Developer instructions', $payload['instructions']);
            $tools = $configured->getToolSet(AiFileSystemToolSet::class);
            self::assertNull($tools->getFileSystem('website'));
            self::assertSame(['theme'], array_column($configured->skills()->list(), 'name'));
            $contextFs = $tools->getFileSystem('context');
            self::assertSame(['brain.md', 'instructions.md'], $contextFs->describe()['files']);
            self::assertSame(['brain.md'], $tools->getFileSystem('context-2')->describe()['files']);
            self::assertStringContainsString('Project facts', json_encode($contextFs->read('brain.md'), JSON_THROW_ON_ERROR));
            $templates = $tools->getFileSystem('templates');
            self::assertStringContainsString('Mock template', json_encode($templates->read('index.md'), JSON_THROW_ON_ERROR));
            $rules = $tools->getFileSystem('user-rules');
            self::assertSame(['rules.md'], $rules->describe()['files']);

            // Read-only bleibt die sichere Vorgabe fuer alle Workflow-Aufrufer.
            foreach ([[$contextFs, 'brain.md'], [$templates, 'index.md'], [$rules, 'rules.md']] as [$readOnly, $name]) {
                try {
                    $readOnly->edit($name, [['search' => null, 'replacement' => 'Forbidden']]);
                    self::fail('Read-only resource was modified: ' . $name);
                } catch (\RuntimeException $e) {
                    self::assertStringContainsString('not editable', $e->getMessage());
                }
            }

            $writable = $site->configureAiHarness(new AiContext(), allowUserRulesEdit: true);
            $rules = $writable->getToolSet(AiFileSystemToolSet::class)->getFileSystem('user-rules');
            $rules->edit('rules.md', [['search' => 'User preferences', 'replacement' => 'Confirmed rule']]);
            self::assertSame('Confirmed rule', phore_file($root . '/rules.md')->get_contents());
            self::assertSame(['rules.md'], $rules->describe()['files']);

            // Auch das breiteste Website-Preset darf geschuetzte Quellen nicht veraendern.
            $policy = new FileSystemPolicy(
                editable: ['*'],
                creatable: ['*'],
                deletable: ['*'],
                movable: ['*'],
                writeIgnore: $site->getAiResourceWriteIgnore(),
            );
            foreach (['.shiller.yml', 'brain.md', 'facts/brain.md', 'rules.md', 'instructions.md', 'templates/index.md', 'skills/theme/SKILL.md'] as $protected) {
                self::assertFalse($policy->isEditable($protected));
                self::assertFalse($policy->isCreatable($protected));
                self::assertFalse($policy->isDeletable($protected));
                self::assertFalse($policy->isMovable('docs/index.md', $protected));
                self::assertFalse($policy->isMovable($protected, 'docs/index.md'));
            }
            self::assertTrue($policy->isEditable('docs/index.md'));

            // Erst der Aufrufer gibt die ausgewaehlte Datei frei.
            $fs = new AiFileSystem(
                $site->getProjectDirectory(),
                context: $configured,
                id: 'website',
                policy: $policy,
            );
            $fs->edit('docs/index.md', [['search' => 'Original', 'replacement' => 'Changed']]);
            self::assertSame('Changed', phore_file($root . '/docs/index.md')->get_contents());

            // Explizites Opt-in lockert nur den zusaetzlichen Shiller-Ressourcenschutz.
            $configFile = phore_file($root . '/.shiller.yml');
            $configFile->set_contents($configFile->get_contents() . "  allow_protected_resource_writes: true\n");
            $site = new ShillerRepository($root . '/docs', projectRoot: $root);
            $policy = new FileSystemPolicy(
                editable: ['*'],
                creatable: ['*'],
                deletable: ['*'],
                movable: ['*'],
                writeIgnore: $site->getAiResourceWriteIgnore(),
            );
            foreach (['brain.md', 'facts/brain.md', 'instructions.md', 'templates/index.md', 'skills/theme/SKILL.md'] as $path) {
                self::assertTrue($policy->isEditable($path), $path);
                self::assertTrue($policy->isCreatable($path), $path);
                self::assertTrue($policy->isDeletable($path), $path);
                self::assertTrue($policy->isMovable('docs/index.md', $path), $path);
            }
            self::assertFalse($policy->isEditable('.shiller.yml'));
            self::assertFalse($policy->isEditable('rules.md'));
            $narrowPolicy = new FileSystemPolicy(editable: ['docs/**'], writeIgnore: $site->getAiResourceWriteIgnore());
            self::assertFalse($narrowPolicy->isEditable('skills/theme/SKILL.md'));

            $configured = $site->configureAiHarness(new AiContext());
            $fs = new AiFileSystem($root, context: $configured, id: 'website', policy: $policy);
            $fs->edit('skills/theme/SKILL.md', [['search' => '# Rules', 'replacement' => '# Updated rules']]);
            self::assertStringContainsString('# Updated rules', phore_file($root . '/skills/theme/SKILL.md')->get_contents());
        } finally {
            phore_dir($root)->rmDir(true);
        }
    }

    public function testAlreadyProvidedContextFilesKeepTheirReadOnlyResources(): void
    {
        $root = sys_get_temp_dir() . '/shiller-provided-context-' . bin2hex(random_bytes(6));
        phore_dir($root . '/facts')->mkdir();
        try {
            phore_file($root . '/.shiller.yml')->set_contents(
                "version: 1.0\nadapter: jekyll-polyglot:1.0\n"
                . "context_files: [brain.md, facts/brain.md, retained.md]\n",
            );
            phore_file($root . '/brain.md')->set_contents('Editable project context');
            phore_file($root . '/facts/brain.md')->set_contents('Task reference');
            phore_file($root . '/retained.md')->set_contents('Prepared reference');

            $context = (new ShillerAiContextFactory($root))->configure(
                new AiContext(),
                providedContextFiles: ['brain.md', $root . '/facts/brain.md'],
            );
            $prepared = (new ReflectionProperty(AiContext::class, 'prompts'))->getValue($context);
            $files = array_values(array_filter($prepared, static fn($item): bool => $item instanceof FilePrompt));
            self::assertSame([$root . '/retained.md'], array_map(
                static fn(FilePrompt $prompt): string => $prompt->fileName,
                $files,
            ));

            // Ausgelassene Prompt-Inhalte bleiben lesbare, geschuetzte Ressourcen.
            $tools = $context->getToolSet(AiFileSystemToolSet::class);
            $resource = $tools->getFileSystem('context');
            self::assertSame(['brain.md', 'retained.md'], $resource->describe()['files']);
            self::assertSame(['brain.md'], $tools->getFileSystem('context-2')->describe()['files']);
            self::assertStringContainsString('Editable project context', json_encode($resource->read('brain.md'), JSON_THROW_ON_ERROR));
            try {
                $resource->edit('brain.md', [['search' => null, 'replacement' => 'Forbidden']]);
                self::fail('Already provided context resource became writable.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('not editable', $exception->getMessage());
            }
        } finally {
            phore_dir($root)->rmDir(true);
        }
    }
}
