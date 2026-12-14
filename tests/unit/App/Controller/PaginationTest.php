<?php

declare(strict_types=1);

namespace GitList\App\Controller;

use GitList\Repository\Index;
use GitList\SCM\System\Git\CommandLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class PaginationTest extends TestCase
{
    protected string $directory;

    public function setUp(): void
    {
        $this->directory = sprintf('%s/gitlist-%s', sys_get_temp_dir(), uniqid());
        $path = $this->directory.'/repo';
        (new Filesystem())->mkdir($path);

        $commits = '';

        for ($number = 1; $number <= 102; ++$number) {
            $commits .= sprintf("commit refs/heads/master\ncommitter A <a@example.com> %d +0000\ndata 1\nm\nM 644 inline a.txt\ndata 3\n%03d\n", $number, $number);
        }

        (new Process(['git', '-c', 'init.defaultBranch=master', 'init', '--quiet'], $path))->mustRun();
        (new Process(['git', 'fast-import', '--quiet'], $path, null, $commits))->mustRun();
    }

    public function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('getPageSizes')]
    public function testIsLimitingCommitsPerPage(int $configured, array $query, int $expected): void
    {
        $template = '{% for commits in commitGroups %}{% for commit in commits %}.{% endfor %}{% endfor %}';
        $templating = new Environment(new ArrayLoader(['Commit/list.html.twig' => $template, 'Blob/history.html.twig' => $template]));
        $index = new Index([$this->directory], [], '0', [new CommandLine()]);
        $request = new Request($query);

        $list = (new Commit($templating, $index, $configured))->list($request, 'repo', 'master');
        $history = (new Blob($templating, $index, $configured))->showHistory($request, 'repo', 'master/a.txt');

        $this->assertSame($expected, strlen((string) $list->getContent()));
        $this->assertSame($expected, strlen((string) $history->getContent()));
    }

    /**
     * @return array<string, array{int, array<string, string>, int}>
     */
    public static function getPageSizes(): array
    {
        return [
            'configured' => [10, [], 10],
            'requested' => [10, ['perPage' => '5'], 5],
            'too large' => [10, ['perPage' => '100000'], 100],
            'negative' => [10, ['perPage' => '-1'], 1],
            'configured above limit' => [101, [], 101],
            'requested above configured limit' => [101, ['perPage' => '100000'], 101],
        ];
    }
}
