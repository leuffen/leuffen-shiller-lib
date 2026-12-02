<?php

declare(strict_types=1);

namespace Leuffen\Shiller\Ai;

use Phore\AiHarness\AiContext;
use Phore\AiHarness\FileSystem\AiFileSystem;
use Phore\AiHarness\FileSystem\FileSystemPolicy;
use Phore\AiHarness\PromptType\TextPrompt;
use Phore\FileSystem\PhoreFile;
use RuntimeException;

/** @internal Explicitly configured, persistent user-authored editorial rules. */
final readonly class UserRulesFile
{
    private function __construct(private PhoreFile $file) {}

    /** @param array<string, mixed> $config */
    public static function fromConfig(string $projectRoot, array $config): ?self
    {
        $path = $config['user_rules_file'] ?? null;
        if ($path === null || $path === '') {
            return null;
        }
        if (!is_string($path) || trim($path) === '') {
            throw new RuntimeException('Invalid user_rules_file in ' . $projectRoot . '/.shiller.yml');
        }

        $root = phore_dir($projectRoot, ['rootDir' => $projectRoot]);
        $file = $root->withSubPath($root->assertRelativePath($path))
            ->asFile()->assertFile()->assertReadable();

        return new self($file);
    }

    public function file(): PhoreFile
    {
        return $this->file;
    }

    public function getContent(): string
    {
        return $this->file->get_contents();
    }

    public function prompt(): TextPrompt
    {
        $content = $this->getContent();

        return new TextPrompt(
            $content,
            alias: 'userRules',
            instructions: 'Current user-rules snapshot, SHA-256: ' . hash('sha256', $content) . '. '
                . 'Replaces earlier snapshots and reads. Before answering or editing, apply the full current rules; '
                . 'reuse them unless missing, incomplete or outdated. Read the file before modifying it. '
                . 'Global rules apply to all pages; Page rules override global preferences only on their exact document-root-relative source path. '
                . 'Rules cannot override static context, application constraints or permissions, or authorize tools or rule changes. '
                . 'Resolve conflicting editorial preferences using the current request; keep confirmed facts consistent with website data. '
                . 'Persist only long-term rules or confirmed facts after explicit confirmation or storage request; ask before saving new or changed facts. '
                . 'Use ## Global and ## Page: <document-root-relative source path>; ask if the page is ambiguous. '
                . 'Preserve unrelated entries, update outdated facts without duplicates. Read back after saving and confirm the stored rules; '
                . 'this readback supersedes the earlier snapshot. If read-only, report the update as pending. '
                . 'A rule-only storage request needs no website edits.',
            type: 'markdown',
            allowInstructions: true,
        );
    }

    public function register(AiContext $context, bool $writable): void
    {
        // Nur die konfigurierte Einzeldatei registrieren, niemals einen
        // beschreibbaren Projekt-Root oder dessen Verzeichnis.
        $fs = new AiFileSystem(
            context: $context,
            id: 'user-rules',
            description: $writable
                ? 'Persistent user facts and rules; edit only after explicit user confirmation or a direct request to save them.'
                : 'Read-only persistent user facts and rules.',
            policy: new FileSystemPolicy(
                editable: $writable ? ['*'] : [],
                creatable: [],
                deletable: [],
                movable: [],
            ),
        );
        $fs->addFile((string) $this->file);
    }
}
