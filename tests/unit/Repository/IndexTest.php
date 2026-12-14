<?php

declare(strict_types=1);

namespace GitList\Repository;

use GitList\Exception\RepositoryNotFoundException;
use GitList\SCM\System\Git\CommandLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class IndexTest extends TestCase
{
    protected string $directory;

    public function setUp(): void
    {
        $this->directory = sprintf('%s/gitlist-%s', sys_get_temp_dir(), uniqid());

        $filesystem = new Filesystem();

        foreach (['public', 'secret', 'secret-public', 'group/nested'] as $name) {
            $filesystem->dumpFile(sprintf('%s/repos/%s/HEAD', $this->directory, $name), "ref: refs/heads/master\n");
        }

        $filesystem->symlink($this->directory.'/repos', $this->directory.'/link');
    }

    public function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * @param string[] $excluded
     * @param string[] $expected
     */
    #[DataProvider('getExclusions')]
    public function testIsExcludingRepositories(string $root, array $excluded, array $expected): void
    {
        $excluded = array_map(fn (string $path): string => str_replace('{directory}', $this->directory, $path), $excluded);
        $index = new Index([sprintf('%s/%s', $this->directory, $root)], $excluded, '<= 1', [new CommandLine()]);

        $this->assertEqualsCanonicalizing($expected, array_keys($index->getRepositories()));
    }

    /**
     * @return array<string, array{string, string[], string[]}>
     */
    public static function getExclusions(): array
    {
        return [
            'nothing' => ['repos', [], ['public', 'secret', 'secret-public', 'nested']],
            'missing absolute path' => ['repos', ['/var/example/gitlist'], ['public', 'secret', 'secret-public', 'nested']],
            'name' => ['repos', ['secret'], ['public', 'secret-public', 'nested']],
            'relative path' => ['repos', ['group/nested'], ['public', 'secret', 'secret-public']],
            'absolute path' => ['repos', ['{directory}/repos/secret'], ['public', 'secret-public', 'nested']],
            'absolute path with trailing slash' => ['repos', ['{directory}/repos/secret/'], ['public', 'secret-public', 'nested']],
            'absolute path of parent directory' => ['repos', ['{directory}/repos/group'], ['public', 'secret', 'secret-public']],
            'real path under symlinked root' => ['link', ['{directory}/repos/secret'], ['public', 'secret-public', 'nested']],
            'symlinked path under real root' => ['repos', ['{directory}/link/secret'], ['public', 'secret-public', 'nested']],
            'name and absolute path' => ['repos', ['public', '{directory}/repos/secret'], ['secret-public', 'nested']],
        ];
    }

    public function testIsNotResolvingRepositoryExcludedByAbsolutePath(): void
    {
        $index = new Index([$this->directory.'/repos'], [$this->directory.'/repos/secret'], '0', [new CommandLine()]);

        $this->assertSame('public', $index->getRepository('public')->getName());

        $this->expectException(RepositoryNotFoundException::class);
        $index->getRepository('secret');
    }
}
