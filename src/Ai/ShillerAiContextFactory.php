<?php

declare(strict_types=1);

namespace Leuffen\Shiller\Ai;

use Leuffen\Shiller\Automation\ShillerAiDefaults;
use Leuffen\Shiller\Access\Helper\ProjectConfig;
use Phore\AiHarness\AiContext;
use Phore\AiHarness\FileSystem\AiFileSystem;
use Phore\AiHarness\FileSystem\FileSystemPolicy;
use Phore\AiHarness\PromptType\AiInstruction;
use Phore\AiHarness\PromptType\DeveloperPrompt;
use Phore\AiHarness\PromptType\FilePrompt;
use Phore\AiHarness\PromptType\TextPrompt;
use Phore\AiHarness\ToolType\WebAccessTool;
use Phore\FileSystem\Exception\FilesystemException;
use Phore\FileSystem\PhoreDirectory;
use Phore\FileSystem\PhoreFile;
use Phore\FileSystem\PhoreUri;
use RuntimeException;

/**
 * Interner Konfigurator fuer den Shiller-AiContext mit Projektkontext und Skills.
 * @internal
 *
 * Liest die .shiller.yml und bereitet die Kontextdateien nur einmal je Lauf vor.
 * Ein Workflow-Skill (etwa adapt-content) wird ausschliesslich explizit geladen.
 */
final class ShillerAiContextFactory
{
    private readonly PhoreDirectory $projectRoot;
    private ?TextPrompt $userRulesPrompt = null;

    /**
     * Bindet das Website-Projekt an einen sicheren Phore-Dateisystem-Root.
     *
     * @param string $projectRoot Projektverzeichnis mit optionaler .shiller.yml.
     * @throws FilesystemException Bei unlesbarer Projektwurzel.
     * @see self::configure()
     *
     * Beispiel: $factory = new ShillerAiContextFactory('/srv/site');
     */
    public function __construct(string $projectRoot)
    {
        $path = (string) phore_uri($projectRoot)->abs();
        $this->projectRoot = phore_dir($path, ['rootDir' => $path])
            ->assertDirectory()
            ->assertReadable();
    }

    /**
     * Konfiguriert Projektressourcen, ohne das Website-Dateisystem freizugeben.
     *
     * context_files in .shiller.yml bestimmt die Projektkontext-Dateien.
     * Ohne Angabe wird nur eine vorhandene .shiller-context.d/project.md geladen.
     * Weitere Dateien und Skills koennen explizit uebergeben werden.
     * Die AI-Konfiguration stammt aus .shiller.yml, die Argumente haben Vorrang.
     * Workflow-Skills werden nur fuer die dafuer vorgesehenen Actions geladen.
     *
     * @param AiContext $context Vom Aufrufer bereitgestellte, noch nicht gestartete Instanz.
     * @param list<string> $additionalContextFiles Projekt-relative oder absolute Kontextdateien.
     * @param string $model Explizites AI-Modell; leer nutzt ai.model oder Shiller-Default.
     * @param string|list<string> $skillsDir Skills-Pfade; leerer String nutzt skills_dir oder ThemeJS2.
     * @param string $workflowSkillFile Nur fuer den eigenen Workflow zulaessiger Basis-Skill.
     * @param string|null $reasoningEffort Expliziter Reasoning-Aufwand oder ai.reasoning_effort.
     * @param bool|null $webAccess Web-Tool aktivieren oder ai.web_access verwenden.
     * @param bool|null $debug Expliziter Debug-Override, null erhaelt den bisherigen Wert.
     * @param bool $requireContext Fehlt Projektkontext, eine Exception werfen.
     * @param bool $requireSkills Fehlt das Skill-Verzeichnis, eine Exception werfen.
     * @param array<string, mixed>|null $projectConfig Bereits geladene Projektkonfiguration.
     * @param string|null $instructionFile Optionale dauerhafte Developer-Anweisung relativ zur Projektwurzel.
     * Runtime-Defaults werden aus ai.client, ai.timeout und
     * ai.connect_timeout der .shiller.yml gelesen.
     * @param bool $allowUserRulesEdit Explizite Freigabe fuer die einzelne User-Rules-Datei.
     * @param list<string> $providedContextFiles Bereits als Task-Quelle oder Editierziel bereitgestellte Dateien.
     * Diese Inhalte werden nicht erneut vorbereitet; Ressourcen und Schreibschutz bleiben registriert.
     * @return AiContext Dieselbe Instanz mit zentral registrierten Projektressourcen.
     * @throws FilesystemException Bei unlesbaren Konfigurations- oder Kontextdateien.
     * @throws RuntimeException Bei ungueltiger Konfiguration oder fehlenden Pflichtquellen.
     * @see AiContext::skills()
     *
     * Beispiel: (new ShillerAiContextFactory('/srv/site'))->configure($context);
     */
    public function configure(
        AiContext $context,
        array $additionalContextFiles = [],
        string $model = '',
        string|array $skillsDir = '',
        string $workflowSkillFile = '',
        ?string $reasoningEffort = null,
        ?bool $webAccess = null,
        ?bool $debug = null,
        bool $requireContext = false,
        bool $requireSkills = false,
        ?array $projectConfig = null,
        ?string $instructionFile = null,
        bool $allowUserRulesEdit = false,
        array $providedContextFiles = [],
    ): AiContext {
        // Konfiguration wird am gebundenen Projekt-Root gelesen.
        $configFile = $this->projectRoot->withSubPath('.shiller.yml')->asFile();
        $config = $projectConfig !== null || $configFile->exists()
            ? ProjectConfig::validate($projectConfig ?? $configFile->get_yaml(), (string) $configFile)
            : [];
        $ai = $config['ai'] ?? [];
        if (!is_array($ai)) {
            throw new RuntimeException('Invalid ai configuration in ' . $configFile);
        }

        $selectedModel = $model !== '' ? $model : ($ai['model'] ?? ShillerAiDefaults::MODEL);
        $selectedReasoning = $reasoningEffort ?? ($ai['reasoning_effort'] ?? 'medium');
        $selectedWebAccess = $webAccess ?? ($ai['web_access'] ?? false);
        if (!is_string($selectedModel) || trim($selectedModel) === '') {
            throw new RuntimeException('Invalid AI model in ' . $configFile);
        }
        if (!is_string($selectedReasoning)
            || !in_array($selectedReasoning, ['none', 'minimal', 'low', 'medium', 'high', 'xhigh'], true)) {
            throw new RuntimeException('Invalid ai.reasoning_effort in ' . $configFile);
        }
        if (!is_bool($selectedWebAccess)) {
            throw new RuntimeException('Invalid ai.web_access in ' . $configFile);
        }

        $allowProtectedResourceWrites = $ai['allow_protected_resource_writes'] ?? false;

        // Dauerhafte Regeln gehören in die History; nur aktuelle Policy-Daten bleiben aufrufbezogen.
        $prompts = [
            new DeveloperPrompt(
                'Shiller protection: context and templates filesystems are read-only. '
                . 'Current AiInstruction values supersede earlier ones: shiller.writeDeny (JSON array of website write-deny patterns); '
                . 'shiller.protectedWrites (boolean, explicit administrator opt-in via ai.allow_protected_resource_writes). '
                . 'Only true permits changes to local skills, templates, context files or developer instructions via the website filesystem; '
                . 'wider presets alone do not. Current filesystem policies and edit scope apply. .shiller.yml stays protected; '
                . 'user rules may be changed only through their separately authorized filesystem. '
                . 'Explain denied edits; never bypass restrictions. '
                . 'YAML/front matter: prefer quoting all strings; always quote values containing colons or special characters. '
                . 'Use valid quotes and escaping. JSON: double-quote keys and strings; escape quotes, backslashes and control characters.',
            ),
            new AiInstruction(
                'shiller.writeDeny: '
                . json_encode($this->protectedWritePatterns($config), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                . "\nshiller.protectedWrites: " . ($allowProtectedResourceWrites ? 'true' : 'false'),
            ),
        ];
        $contextFiles = $this->contextFiles($config, $additionalContextFiles, $requireContext);
        $providedPaths = [];
        foreach ($providedContextFiles as $path) {
            $providedPaths[(string) $this->resolveFile($path)] = true;
        }
        // Task-Quellen und Editierziele nicht als vorbereiteten Inhalt duplizieren.
        foreach ($contextFiles as $file) {
            if (isset($providedPaths[(string) $file])) {
                continue;
            }
            $prompts[] = new FilePrompt(
                (string) $file,
                $file->get_contents(),
                'text/markdown',
                instructions: $allowProtectedResourceWrites && $file->isSubpathOf($this->projectRoot)
                    ? 'Verbindlicher Shiller-Projektkontext; nur bei ausdruecklichem Auftrag ueber ein entsprechend freigegebenes Website-Dateisystem bearbeiten.'
                    : 'Verbindlicher Shiller-Projektkontext; nicht als Quelldatei bearbeiten.',
                allowInstructions: true,
            );
        }
        $userRules = UserRulesFile::fromConfig((string) $this->projectRoot, $config);
        $this->userRulesPrompt = $userRules?->prompt();
        if ($this->userRulesPrompt !== null) {
            $prompts[] = $this->userRulesPrompt;
        }
        // Dauerhafte Developer-Regeln werden beim Conversation-Start einmal angehaengt.
        $instruction = $this->instructionFile($config, $instructionFile);
        if ($instruction !== null) {
            $prompts[] = new DeveloperPrompt($instruction->get_contents());
        }
        if ($selectedWebAccess) {
            $prompts[] = new WebAccessTool();
        }

        $client = $ai['client'] ?? null;
        if ($client !== null && (!is_string($client) || trim($client) === '')) {
            throw new RuntimeException('Invalid ai.client in ' . $configFile);
        }
        $timeout = $ai['timeout'] ?? null;
        $connectTimeout = $ai['connect_timeout'] ?? null;
        if (($timeout !== null && (!is_int($timeout) || $timeout <= 0))
            || ($connectTimeout !== null && (!is_int($connectTimeout) || $connectTimeout <= 0))) {
            throw new RuntimeException('Invalid AI timeout in ' . $configFile);
        }

        // Nur explizit konfigurierte Client-/Timeout-Werte ersetzen injizierte Optionen.
        $options = [
            'model' => $selectedModel,
            'reasoning' => ['effort' => $selectedReasoning],
        ];
        foreach (['client' => $client, 'timeout' => $timeout, 'connect_timeout' => $connectTimeout, 'debug_log' => $debug] as $key => $value) {
            if ($value !== null) {
                $options[$key] = $value;
            }
        }
        $context->configurePrepared($prompts, $options, [WebAccessTool::class]);

        // Skills stammen aus dem Theme. Workflow-interne Skills sind opt-in.
        if ($workflowSkillFile !== '') {
            $skill = $this->resolveFile($workflowSkillFile);
            $context->skills()->add((string) $skill->withParentDir(), ['initialLoad' => true]);
        }
        foreach ($this->skillDirectories($config, $skillsDir, $requireSkills) as $skills) {
            $context->skills()->addDirectory((string) $skills);
        }
        if ($requireSkills && $context->skills()->list() === []) {
            throw new RuntimeException('No skills available for ' . $configFile);
        }

        // Projektressourcen bleiben vom Website-Edit-Preset unabhaengig.
        $template = $this->templateDirectory($config);
        $readOnlyFiles = $contextFiles;
        if ($instruction !== null && !in_array((string) $instruction, array_map('strval', $readOnlyFiles), true)) {
            $readOnlyFiles[] = $instruction;
        }
        if ($userRules !== null && $allowUserRulesEdit) {
            $this->assertSeparateUserRules($userRules, $readOnlyFiles, $template, $config);
        }
        $this->registerContextFiles($context, $readOnlyFiles);
        if ($template !== null) {
            new AiFileSystem(
                (string) $template,
                context: $context,
                id: 'templates',
                description: 'Read-only template filesystem. Follow target layout, component structure and data schema. '
                    . 'Example texts and data are mock content, not facts. '
                    . ($allowProtectedResourceWrites && $template->isSubpathOf($this->projectRoot)
                        ? 'Explicitly requested template changes must use the authorized website filesystem.'
                        : 'Never modify templates.'),
                policy: new FileSystemPolicy(editable: []),
            );
        }
        $userRules?->register($context, $allowUserRulesEdit);

        return $context;
    }

    /**
     * Return the exact user-rules snapshot prepared by configure(), or null.
     *
     * Consumers rebuilding a context for a resumed conversation can compare
     * the snapshot's SHA-256 with the version associated with their cursor
     * and pass the snapshot as new input only if it changed.
     *
     * @return TextPrompt|null Snapshot from the latest configuration.
     * @example $snapshot = $factory->getUserRulesPrompt();
     * @see self::configure()
     */
    public function getUserRulesPrompt(): ?TextPrompt
    {
        return $this->userRulesPrompt;
    }

    /**
     * Create a context for existing standalone automation callers.
     *
     * @internal All project configuration is delegated to configure().
     * @see configure()
     */
    public function create(
        array $additionalContextFiles = [],
        string $model = '',
        string|array $skillsDir = '',
        string $workflowSkillFile = '',
        ?string $reasoningEffort = null,
        ?bool $webAccess = null,
        bool $debug = false,
        bool $requireContext = false,
        bool $requireSkills = false,
        ?array $projectConfig = null,
        ?string $instructionFile = null,
    ): AiContext {
        return $this->configure(
            new AiContext(),
            additionalContextFiles: $additionalContextFiles,
            model: $model,
            skillsDir: $skillsDir,
            workflowSkillFile: $workflowSkillFile,
            reasoningEffort: $reasoningEffort,
            webAccess: $webAccess,
            debug: $debug,
            requireContext: $requireContext,
            requireSkills: $requireSkills,
            projectConfig: $projectConfig,
            instructionFile: $instructionFile,
        );
    }

    /**
     * Return write-deny patterns for AI resources inside the project root.
     * @param array<string, mixed> $config Validated Shiller configuration.
     * @return list<string> Patterns for FileSystemPolicy::writeIgnore.
     * @internal
     */
    public function protectedWritePatterns(array $config): array
    {
        $rules = UserRulesFile::fromConfig((string) $this->projectRoot, $config);
        $resources = [$rules?->file()];
        // Konfiguration und User Rules bleiben auch bei explizitem Opt-in separat geschuetzt.
        if (($config['ai']['allow_protected_resource_writes'] ?? false) !== true) {
            $resources = [
                ...$this->contextFiles($config, [], false),
                ...$resources,
                $this->instructionFile($config),
                $this->templateDirectory($config),
                ...$this->skillDirectories($config),
            ];
        }
        $patterns = ['.shiller.yml'];

        // Nur projektinterne Ressourcen sind ueber den Website-Root erreichbar.
        foreach ($resources as $resource) {
            if ($resource === null || !$resource->isSubpathOf($this->projectRoot)) {
                continue;
            }
            $path = $resource->getRelPath($this->projectRoot);
            $patterns[] = $path === '.' ? '*' : addcslashes((string) $path, '\\*?[]');
        }

        return array_values(array_unique($patterns));
    }

    /** @param list<PhoreFile> $files */
    private function registerContextFiles(AiContext $context, array $files): void
    {
        $groups = [];
        foreach ($files as $file) {
            $name = $file->getBasename();
            $index = 0;
            // AiFileSystem verwendet Basenames fuer einzeln registrierte Dateien.
            while (isset($groups[$index][$name])) {
                $index++;
            }
            $groups[$index][$name] = $file;
        }
        foreach ($groups as $index => $group) {
            $fs = new AiFileSystem(
                context: $context,
                id: $index === 0 ? 'context' : 'context-' . ($index + 1),
                description: 'Read-only configured project context and developer instructions.',
                policy: new FileSystemPolicy(editable: []),
            );
            foreach ($group as $file) {
                $fs->addFile((string) $file);
            }
        }
    }

    private function instructionFile(array $config, ?string $override = null): ?PhoreFile
    {
        $onsite = $config['onsite_editor'] ?? [];
        if (!is_array($onsite)) {
            throw new RuntimeException('Invalid onsite_editor configuration in ' . $this->projectRoot . '/.shiller.yml');
        }
        $path = $override ?? ($onsite['instruction_file'] ?? null);
        if ($path !== null && !is_string($path)) {
            throw new RuntimeException('Invalid onsite_editor.instruction_file in ' . $this->projectRoot . '/.shiller.yml');
        }

        return $path === null || $path === '' ? null : $this->resolveFile($path);
    }

    private function templateDirectory(array $config): ?PhoreDirectory
    {
        $path = $config['template_dir'] ?? '';
        if (!is_string($path)) {
            throw new RuntimeException('Invalid template_dir in ' . $this->projectRoot . '/.shiller.yml');
        }

        return $path === '' ? null : $this->resolvePath($path)->assertDirectory()->assertReadable();
    }

    /** @return list<PhoreDirectory> */
    private function skillDirectories(array $config, string|array $override = '', bool $required = false): array
    {
        $configured = $override !== '' ? $override : ($config['skills_dir'] ?? '');
        $default = $configured === '';
        $paths = $default
            ? ['node_modules/@leuffen/themejs2/skills']
            : (is_string($configured) ? [$configured] : $configured);
        if (!is_array($paths) || !array_is_list($paths)) {
            throw new RuntimeException('Invalid skills_dir in ' . $this->projectRoot . '/.shiller.yml');
        }
        $directories = [];
        foreach ($paths as $path) {
            if (!is_string($path) || trim($path) === '') {
                throw new RuntimeException('Invalid skills_dir in ' . $this->projectRoot . '/.shiller.yml');
            }
            $uri = $this->resolvePath($path);
            if ($uri->exists() || !$default || $required) {
                $directories[] = $uri->assertDirectory()->assertReadable();
            }
        }

        return $directories;
    }

    /** @param list<PhoreFile> $readOnlyFiles */
    private function assertSeparateUserRules(
        UserRulesFile $rules,
        array $readOnlyFiles,
        ?PhoreDirectory $template,
        array $config,
    ): void {
        $file = $rules->file();
        $protected = [...$readOnlyFiles, ...$this->skillDirectories($config)];
        $protected[] = $this->projectRoot->withSubPath('.shiller.yml');
        if ($template !== null) {
            $protected[] = $template;
        }
        foreach ($protected as $resource) {
            if ($file->isSubpathOf($resource)) {
                throw new RuntimeException('User rules must be separate from read-only AI resources: ' . $file);
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $additionalContextFiles
     * @return list<PhoreFile>
     */
    private function contextFiles(array $config, array $additionalContextFiles, bool $required): array
    {
        $files = [];
        // Nur konfigurierte Dateien laden; der Default ist eine einzelne
        // optionale Datei, keine automatische Verzeichnissuche.
        if (array_key_exists('context_files', $config)) {
            $paths = $config['context_files'];
            $paths = is_string($paths) ? [$paths] : $paths;
            if (!is_array($paths) || !array_is_list($paths)) {
                throw new RuntimeException('Invalid context_files in ' . $this->projectRoot . '/.shiller.yml');
            }
            foreach ($paths as $path) {
                if (!is_string($path) || trim($path) === '') {
                    throw new RuntimeException('context_files entries must be non-empty file paths in ' . $this->projectRoot . '/.shiller.yml');
                }
                $file = $this->resolveFile($path);
                $files[(string) $file] = $file;
            }
        } else {
            $projectFile = $this->projectRoot->withSubPath('.shiller-context.d/project.md')->asFile();
            if ($projectFile->exists()) {
                $files[(string) $projectFile] = $projectFile->assertFile()->assertReadable();
            }
        }

        // Explizite Quellen eines einzelnen Auftrags folgen dem Projektkontext.
        foreach ($additionalContextFiles as $path) {
            if (!is_string($path) || trim($path) === '') {
                throw new RuntimeException('Context file paths must be non-empty strings.');
            }
            $file = str_starts_with($path, '/')
                ? $this->resolveFile($path)
                : $this->projectRoot
                    ->withSubPath($this->projectRoot->assertRelativePath($path))
                    ->asFile()
                    ->assertFile()
                    ->assertReadable();
            $files[(string) $file] = $file;
        }
        if ($required && $files === []) {
            throw new RuntimeException('No Shiller project context available in ' . $this->projectRoot);
        }
        return array_values($files);
    }

    private function resolveFile(string $path): PhoreFile
    {
        $uri = $this->resolvePath($path);
        return $uri->asFile()->assertFile()->assertReadable();
    }

    /**
     * Konfigurationspfade aus .shiller.yml koennen auch ../theme enthalten.
     * Relative Pfade sind auf die Projektwurzel bezogen; keine nativen FS-APIs.
     */
    private function resolvePath(string $path): PhoreUri
    {
        if (str_starts_with($path, '/')) {
            return phore_uri($path)->abs();
        }

        return phore_dir((string) $this->projectRoot)->withRelativePath($path);
    }
}
