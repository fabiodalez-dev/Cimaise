<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs the tag selection of docker-publish.yml with a stubbed `git`. */
final class PublishTagsTest extends TestCase
{
    public static function cases(): array
    {
        $all = ['1.4.9', '1.4.31', '1.5.0', '1.5.1', '1.10.0-rc.1'];
        return [
            'newest release' => ['refs/tags/v1.5.1', '', $all, '1.5.1 1.5 latest', 'true'],
            'numeric, not alphabetic, order' => ['refs/tags/v1.10.0', '', [...$all, '1.10.0'], '1.10.0 1.10 latest', 'true'],
            'old release again' => ['refs/tags/v1.4.9', '', $all, '1.4.9', 'false'],
            'newest of an older line' => ['refs/heads/main', 'v1.4.31', $all, '1.4.31 1.4', 'false'],
            'test release' => ['refs/tags/v1.10.0-rc.1', '', $all, '1.10.0-rc.1', 'false'],
            'no version' => ['refs/heads/main', '', $all, 'latest', 'true'],
            'lookup fails' => ['refs/tags/v1.5.1', '', null, null, null],
            'no release found' => ['refs/tags/v1.5.1', '', [], null, null],
        ];
    }

    /** @param list<string>|null $released */
    #[DataProvider('cases')]
    public function testAliasesOnlyMoveForward(string $ref, string $input, ?array $released, ?string $tags, ?string $latest): void
    {
        $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/docker-publish.yml');
        self::assertSame(1, preg_match('/^        id: cfg\n.*?^        run: \|\n((?:^(?: {10}[^\n]*)?\n)+)/ms', $workflow, $match));
        $script = preg_replace('/^ {10}/m', '', $match[1]);
        // proc_open() drops empty variables, and the step runs with `set -u`.
        $script = "DOCKERHUB_TOKEN= DOCKERHUB_USERNAME= INPUT_TAG='{$input}'\n" . $script;
        $stub = $released === null
            ? 'git() { return 128; }'
            : "git() { printf '%s' '" . implode('', array_map(static fn ($v) => "abc\trefs/tags/v{$v}\n", $released)) . "'; }";
        $output = (string) tempnam(sys_get_temp_dir(), 'cimaise_tags_');
        try {
            // nosemgrep: php.lang.security.exec-use.exec-use -- fixed argv: the repository's own workflow step, with git stubbed.
            $process = proc_open(['bash', '-c', $stub . "\n" . $script], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, [
                'PATH' => (string) getenv('PATH'), 'GITHUB_OUTPUT' => $output,
                'REF' => $ref, 'REPO_URL' => 'https://example.test/repo',
            ]);
            self::assertIsResource($process);
            $exit = proc_close($process);
            $written = (string) file_get_contents($output);
        } finally {
            unlink($output);
        }
        if ($tags === null) {
            self::assertNotSame(0, $exit);
            self::assertSame('', $written);
            return;
        }
        self::assertSame(0, $exit);
        self::assertStringContainsString("tags={$tags}\n", $written);
        self::assertStringContainsString("is_latest={$latest}\n", $written);
    }
}
