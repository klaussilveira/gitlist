<?php

declare(strict_types=1);

namespace GitList\App\Controller;

use GitList\Repository\Index;
use GitList\SCM\System\Git\CommandLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class BlobTest extends TestCase
{
    protected string $directory;

    public function setUp(): void
    {
        $this->directory = sprintf('%s/gitlist-%s', sys_get_temp_dir(), uniqid());
        $path = $this->directory.'/repo';

        $filesystem = new Filesystem();
        $filesystem->dumpFile($path.'/page.html', '<script>alert(1)</script>');
        $filesystem->dumpFile($path.'/image.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        (new Process(['git', '-c', 'init.defaultBranch=master', 'init', '--quiet'], $path))->mustRun();
        (new Process(['git', 'add', '.'], $path))->mustRun();
        (new Process(['git', '-c', 'user.name=A', '-c', 'user.email=a@example.com', '-c', 'commit.gpgsign=false', 'commit', '--quiet', '-m', 'init'], $path))->mustRun();
    }

    public function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    #[DataProvider('getActiveFiles')]
    public function testIsSandboxingRawFiles(string $file, string $mimeType): void
    {
        $index = new Index([$this->directory], [], '0', [new CommandLine()]);
        $controller = new Blob(new Environment(new ArrayLoader()), $index, 10);

        $response = $controller->showRaw('repo', 'master/'.$file);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<script>alert(1)</script>', (string) $response->getContent());
        $this->assertSame($mimeType, $response->headers->get('Content-Type'));
        $this->assertSame('sandbox', $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function getActiveFiles(): array
    {
        return [
            'html' => ['page.html', 'text/html'],
            'svg' => ['image.svg', 'image/svg+xml'],
        ];
    }
}
