<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs the tag selection of docker-publish.yml with stubbed `git` and `docker`. */
final class PublishTagsTest extends TestCase
{
    private const RELEASES = ['1.4.9', '1.4.31', '1.5.0', '1.5.1', '1.10.0-rc.1'];

    /** @return iterable<string, array{string, string, string, string}> */
    public static function versions(): iterable
    {
        yield 'release' => ['refs/tags/v1.5.1', '', '1.5.1', '["1.5","latest"]'];
        yield 'manual run' => ['refs/heads/main', 'v1.4.31', '1.4.31', '["1.4","latest"]'];
        yield 'test release' => ['refs/tags/v1.10.0-rc.1', '', '1.10.0-rc.1', '[]'];
        yield 'no version' => ['refs/heads/main', '', 'latest', '["latest"]'];
    }

    #[DataProvider('versions')]
    public function testTheVersionTagIsAlwaysPublished(string $ref, string $input, string $tag, string $aliases): void
    {
        [$exit, $written] = $this->runStep('cfg', '', ['REF' => $ref, 'INPUT_TAG' => $input, 'DOCKERHUB_TOKEN' => '', 'DOCKERHUB_USERNAME' => '']);
        self::assertSame(0, $exit);
        self::assertStringContainsString("tag={$tag}\n", $written);
        self::assertStringContainsString("aliases={$aliases}\n", $written);
    }

    /** @return iterable<string, array{string, string, list<string>|null, list<string>|null, string|null, string}> */
    public static function aliases(): iterable
    {
        $all = self::RELEASES;
        yield 'newest release' => ['1.5.1', 'latest', $all, $all, '1.5.1', 'built-commit'];
        yield 'numeric, not alphabetic, order' => ['1.10.0', 'latest', [...$all, '1.10.0'], [...$all, '1.10.0'], '1.10.0', 'built-commit'];
        yield 'old release again' => ['1.4.9', '1.4', $all, $all, '1.4.31', 'refs/tags/v1.4.31'];
        yield 'newest of an older line' => ['1.4.31', '1.4', $all, $all, '1.4.31', 'built-commit'];
        yield 'older line does not take latest' => ['1.4.31', 'latest', $all, $all, '1.5.1', 'refs/tags/v1.5.1'];
        // 1.5.2 was tagged after this run started and its own alias job may
        // have been cancelled while it waited behind this one.
        yield 'a newer release finished first' => ['1.5.1', 'latest', [...$all, '1.5.2'], [...$all, '1.5.2'], '1.5.2', 'refs/tags/v1.5.2'];
        yield 'a newer release is still building' => ['1.5.1', 'latest', [...$all, '1.5.2'], $all, '1.5.1', 'built-commit'];
        yield 'git lookup fails' => ['1.5.1', 'latest', null, $all, null, ''];
        yield 'no release found' => ['1.5.1', 'latest', [], $all, null, ''];
        yield 'registry lookup fails' => ['1.5.1', 'latest', $all, null, null, ''];
    }

    /**
     * @param list<string>|null $released  git tags, null = the lookup fails
     * @param list<string>|null $published image tags, null = the lookup fails
     */
    #[DataProvider('aliases')]
    public function testAliasesFollowTheNewestPublishedRelease(string $version, string $alias, ?array $released, ?array $published, ?string $target, string $ref): void
    {
        $git = $released === null
            ? 'git() { return 128; }'
            : "git() { printf '%s' '" . implode('', array_map(static fn ($v) => "abc\trefs/tags/v{$v}\n", $released)) . "'; }";
        $docker = $published === null
            ? 'echo "ERROR: 429 Too Many Requests" >&2; return 1'
            : 'case " ' . implode(' ', $published) . ' " in *" ${4##*:} "*) return 0 ;; esac; echo "ERROR: $4: not found" >&2; return 1';
        $stubs = $git . "\ndocker() { if [ \"\$3\" = create ]; then echo \"moved \$5 \$6\" >> \"\$GITHUB_OUTPUT\"; return 0; fi\n{$docker}; }";

        [$exit, $written] = $this->runStep('move', $stubs, [
            'VERSION' => $version, 'ALIAS' => $alias, 'REPO' => 'Owner/Repo', 'REPO_URL' => 'https://example.test/repo',
            'SHA' => 'built-commit', 'DH_ENABLED' => 'true', 'DOCKERHUB_USERNAME' => 'someone',
        ]);

        if ($target === null) {
            self::assertNotSame(0, $exit);
            self::assertSame('', $written);
            return;
        }
        self::assertSame(0, $exit);
        self::assertSame("moved ghcr.io/owner/repo:{$alias} ghcr.io/owner/repo:{$target}\n"
            . "moved docker.io/someone/cimaise:{$alias} docker.io/someone/cimaise:{$target}\nref={$ref}\n", $written);
    }

    public function testOnlyTheAliasJobCanBeCancelledWhileItWaits(): void
    {
        $jobs = preg_split('/^  (?=\w+:\n)/m', $this->workflow()) ?: [];
        $serialised = array_values(array_filter($jobs, static fn (string $job): bool => str_contains($job, 'concurrency:')));
        self::assertCount(1, $serialised);
        self::assertStringStartsWith('aliases:', $serialised[0]);
        self::assertStringContainsString('cancel-in-progress: false', $serialised[0]);
    }

    private function workflow(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/docker-publish.yml');
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string} exit code and what the step wrote to GITHUB_OUTPUT
     */
    private function runStep(string $id, string $stubs, array $env): array
    {
        self::assertSame(1, preg_match('/^        id: ' . $id . '\n.*?^        run: \|\n((?:^(?: {10}[^\n]*)?\n)+)/ms', $this->workflow(), $match));
        $script = preg_replace('/^ {10}/m', '', $match[1]);
        // proc_open() drops empty variables, and the step runs with `set -u`.
        foreach ($env as $name => $value) {
            $script = $name . '=' . escapeshellarg($value) . "\n" . $script;
        }
        $output = (string) tempnam(sys_get_temp_dir(), 'cimaise_tags_');
        try {
            // nosemgrep: php.lang.security.exec-use.exec-use -- fixed argv: the repository's own workflow step, with git and docker stubbed.
            $process = proc_open(['bash', '-c', $stubs . "\n" . $script], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, [
                'PATH' => (string) getenv('PATH'), 'GITHUB_OUTPUT' => $output,
            ]);
            self::assertIsResource($process);

            return [proc_close($process), (string) file_get_contents($output)];
        } finally {
            unlink($output);
        }
    }
}
