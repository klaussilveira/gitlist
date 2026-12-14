<?php

declare(strict_types=1);

namespace GitList\SCM\System\Mercurial;

use Carbon\Carbon;
use GitList\SCM\Blame;
use GitList\SCM\Blob;
use GitList\SCM\Commit\Criteria;
use GitList\SCM\Commit\Person;
use GitList\SCM\Exception\CommandException;
use GitList\SCM\Exception\InvalidCommitException;
use GitList\SCM\Repository;
use GitList\SCM\Symlink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use ZipArchive;

class CommandLineTest extends TestCase
{
    public const FIXTURE_REPO = FIXTURE_DIR.'/hg-repo';
    public const COMMIT_DATE = '2016-11-23 13:17:29 +0000';

    protected array $temporaryRepositories = [];

    public function setUp(): void
    {
        if (empty(shell_exec('which hg 2> /dev/null'))) {
            $this->markTestSkipped('Mercurial is not available.');
        }
    }

    public function tearDown(): void
    {
        (new Filesystem())->remove($this->temporaryRepositories);
        $this->temporaryRepositories = [];
    }

    public function testIsValidatingRepository(): void
    {
        $commandLine = new CommandLine();
        $this->assertTrue($commandLine->isValidRepository(new Repository(self::FIXTURE_REPO)));
        $this->assertFalse($commandLine->isValidRepository(new Repository('/tmp')));
    }

    public function testIsGettingDescription(): void
    {
        $commandLine = new CommandLine();
        $this->assertEquals('foobar', $commandLine->getDescription(new Repository(self::FIXTURE_REPO)));
    }

    public function testIsNotExpandingVariablesInDescription(): void
    {
        $path = $this->createTemporaryRepository();
        file_put_contents($path.'/.hg/hgrc', "[web]\ndescription = \${PATH} PHP_VERSION\n");

        $this->assertSame('${PATH} PHP_VERSION', (new CommandLine())->getDescription(new Repository($path)));
    }

    public function testIsGettingDefaultBranch(): void
    {
        $commandLine = new CommandLine();
        $this->assertEquals('default', $commandLine->getDefaultBranch(new Repository(self::FIXTURE_REPO)));
    }

    public function testIsGettingBranches(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $branches = $commandLine->getBranches($repository);

        $this->assertCount(2, $branches);

        // Branch master
        $this->assertEquals('master', $branches[0]->getName());
        $this->assertEquals('5ea48553c4dfbba5ee51189bb5a145f75db4b425', $branches[0]->getTarget()->getHash());
        $this->assertEquals('update tags', $branches[0]->getTarget()->getSubject());

        // Branch feature/1.2-dev
        $this->assertEquals('feature/1.2-dev', $branches[1]->getName());
        $this->assertEquals('7bc72b056e7c13b3d7a2f8fdb2d3fbb5556a7ec2', $branches[1]->getTarget()->getHash());
        $this->assertEquals('Added symlink.', $branches[1]->getTarget()->getSubject());
    }

    public function testIsGettingTags(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $tags = $commandLine->getTags($repository);

        $this->assertCount(2, $tags);

        $this->assertEquals('update tags', $tags[0]->getSubject());
        $this->assertEquals('tip', $tags[0]->getName());
        $this->assertEquals('5ea48553c4dfbba5ee51189bb5a145f75db4b425', $tags[0]->getTarget()->getHash());

        $this->assertEquals('Added new config.', $tags[1]->getSubject());
        $this->assertEquals('1.2', $tags[1]->getName());
        $this->assertEquals('8acbca7fcefa3029c29d6a3eb4a676e607a73c81', $tags[1]->getTarget()->getHash());
        $this->assertEquals('8acbca7fcefa', $tags[1]->getTarget()->getShortHash());
    }

    public function testIsGettingTree(): never
    {
        // Todo: Implement Mercurial tree parsing
        $this->markTestIncomplete();

        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $tree = $commandLine->getTree($repository);

        static::assertEquals('tip', $tree->getHash());
        static::assertCount(4, $tree->getChildren());

        $file1 = $tree->getChildren()[0];
        static::assertInstanceOf(Tree::class, $file1);
        static::assertEquals('mm', $file1->getName());
        static::assertEquals('3ef8d557da820c5c0fbb3a47c0f4b16cabd01a4c', $file1->getHash());
        static::assertEquals('644', $file1->getMode());
        static::assertEquals(0, $file1->getSize());

        $file2 = $tree->getChildren()[1];
        static::assertInstanceOf(Symlink::class, $file2);
        static::assertEquals('old.json', $file2->getName());
        static::assertEquals('new.json', $file2->getTarget());
        static::assertEquals('fed4d44d9baa4e47f0f29da6cf76a53fa6252225', $file2->getHash());
        static::assertEquals('644', $file2->getMode());
        static::assertEquals(0, $file2->getSize());

        $file3 = $tree->getChildren()[2];
        static::assertInstanceOf(Tree::class, $file3);
        static::assertEquals('src', $file3->getName());
        static::assertEquals('8afa803b8db8f69d45ca64f6e75abd240f5c4417', $file3->getHash());
        static::assertEquals('644', $file3->getMode());
        static::assertEquals(0, $file3->getSize());

        $file4 = $tree->getChildren()[3];
        static::assertInstanceOf(Blob::class, $file4);
        static::assertEquals('test.json', $file4->getName());
        static::assertEquals('b80de5d138758541c5f05265ad144ab9fa86d1db', $file4->getHash());
        static::assertEquals('644', $file4->getMode());
        static::assertEquals(0, $file4->getSize());
    }

    public function testIsGettingRecursiveTree(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $tree = $commandLine->getRecursiveTree($repository);

        $this->assertEquals('tip', $tree->getHash());
        $this->assertCount(6, $tree->getChildren());

        $file1 = $tree->getChildren()[0];
        $this->assertInstanceOf(Blob::class, $file1);
        $this->assertEquals('mm/cma.c', $file1->getName());
        $this->assertEquals('3ef8d557da820c5c0fbb3a47c0f4b16cabd01a4c', $file1->getHash());
        $this->assertEquals('644', $file1->getMode());
        $this->assertEquals(0, $file1->getSize());

        $file2 = $tree->getChildren()[1];
        $this->assertInstanceOf(Blob::class, $file2);
        $this->assertEquals('mm/cma.h', $file2->getName());
        $this->assertEquals('a1a1554ed45995782acadb10747e32246bc0d3f8', $file2->getHash());
        $this->assertEquals('644', $file2->getMode());
        $this->assertEquals(0, $file2->getSize());

        $file3 = $tree->getChildren()[2];
        $this->assertInstanceOf(Symlink::class, $file3);
        $this->assertEquals('old.json', $file3->getName());
        $this->assertEquals('new.json', $file3->getTarget());
        $this->assertEquals('fed4d44d9baa4e47f0f29da6cf76a53fa6252225', $file3->getHash());
        $this->assertEquals('644', $file3->getMode());
        $this->assertEquals(0, $file3->getSize());

        $file4 = $tree->getChildren()[3];
        $this->assertInstanceOf(Blob::class, $file4);
        $this->assertEquals('src/index.php', $file4->getName());
        $this->assertEquals('8afa803b8db8f69d45ca64f6e75abd240f5c4417', $file4->getHash());
        $this->assertEquals('644', $file4->getMode());
        $this->assertEquals(0, $file4->getSize());

        $file5 = $tree->getChildren()[4];
        $this->assertInstanceOf(Blob::class, $file5);
        $this->assertEquals('src/test.php', $file5->getName());
        $this->assertEquals('b80de5d138758541c5f05265ad144ab9fa86d1db', $file5->getHash());
        $this->assertEquals('644', $file5->getMode());
        $this->assertEquals(0, $file5->getSize());

        $file6 = $tree->getChildren()[5];
        $this->assertInstanceOf(Blob::class, $file6);
        $this->assertEquals('test.json', $file6->getName());
        $this->assertEquals('b80de5d138758541c5f05265ad144ab9fa86d1db', $file6->getHash());
        $this->assertEquals('644', $file6->getMode());
        $this->assertEquals(0, $file6->getSize());
    }

    public function testIsGettingPathTree(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $tree = $commandLine->getPathTree($repository, 'mm/');

        $this->assertEquals('tip', $tree->getHash());
        $children = $tree->getChildren();
        $this->assertCount(2, $children);

        $file1 = $children[0];
        $this->assertInstanceOf(Blob::class, $file1);
        $this->assertEquals('mm/cma.c', $file1->getName());
        $this->assertEquals('3ef8d557da820c5c0fbb3a47c0f4b16cabd01a4c', $file1->getHash());
        $this->assertEquals('644', $file1->getMode());
        $this->assertEquals(0, $file1->getSize());

        $file2 = $children[1];
        $this->assertInstanceOf(Blob::class, $file2);
        $this->assertEquals('mm/cma.h', $file2->getName());
        $this->assertEquals('a1a1554ed45995782acadb10747e32246bc0d3f8', $file2->getHash());
        $this->assertEquals('644', $file2->getMode());
        $this->assertEquals(0, $file2->getSize());
    }

    public function testIsGettingCommits(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $commits = $commandLine->getCommits($repository);

        $commit1 = $commits['5ea48553c4df'];
        $this->assertEquals('5ea48553c4dfbba5ee51189bb5a145f75db4b425', $commit1->getHash());
        $this->assertEquals('update tags', $commit1->getSubject());
        $this->assertInstanceOf(Person::class, $commit1->getAuthor());
        $this->assertEquals('convert-repo', $commit1->getAuthor()->getEmail());
        $this->assertEquals('convert-repo', $commit1->getAuthor()->getName());
        $this->assertEquals('2017-12-29 22:08:29', $commit1->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit2 = $commits['d471ea0b4d78'];
        $this->assertEquals('d471ea0b4d78d5296f7c266161ba79f1f0be4927', $commit2->getHash());
        $this->assertEquals('Fixed mm.', $commit2->getSubject());
        $this->assertInstanceOf(Person::class, $commit2->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit2->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit2->getAuthor()->getName());
        $this->assertEquals('2016-11-24 10:30:04', $commit2->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit3 = $commits['4447d3262dcd'];
        $this->assertEquals('4447d3262dcd2ec2a122813ae6dcb64b4941a305', $commit3->getHash());
        $this->assertEquals('Added mm.', $commit3->getSubject());
        $this->assertInstanceOf(Person::class, $commit3->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit3->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit3->getAuthor()->getName());
        $this->assertEquals('2016-11-24 10:28:56', $commit3->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit4 = $commits['828cda676385'];
        $this->assertEquals('828cda676385bf21433a1c313c1b3bb84ef87232', $commit4->getHash());
        $this->assertEquals('Added symlink.', $commit4->getSubject());
        $this->assertInstanceOf(Person::class, $commit4->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit4->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit4->getAuthor()->getName());
        $this->assertEquals('2016-11-23 15:55:30', $commit4->getCommitedAt()->format('Y-m-d H:i:s'));
    }

    public function testIsGettingCommitsWithPagination(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $commits = $commandLine->getCommits($repository, 'tip', 1, 3);
        $this->assertCount(3, $commits);

        $commits = $commandLine->getCommits($repository, 'tip', 2, 3);
        $this->assertCount(3, $commits);
    }

    public function testIsGettingCommitsFromPath(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $commits = $commandLine->getCommitsFromPath($repository, 'mm/cma.c');
        $this->assertCount(2, $commits);

        $commit1 = $commits['d471ea0b4d78'];
        $this->assertEquals('d471ea0b4d78d5296f7c266161ba79f1f0be4927', $commit1->getHash());
        $this->assertEquals('Fixed mm.', $commit1->getSubject());
        $this->assertInstanceOf(Person::class, $commit1->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit1->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit1->getAuthor()->getName());
        $this->assertEquals('2016-11-24 10:30:04', $commit1->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit2 = $commits['4447d3262dcd'];
        $this->assertEquals('4447d3262dcd2ec2a122813ae6dcb64b4941a305', $commit2->getHash());
        $this->assertEquals('Added mm.', $commit2->getSubject());
        $this->assertInstanceOf(Person::class, $commit2->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit2->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit2->getAuthor()->getName());
        $this->assertEquals('2016-11-24 10:28:56', $commit2->getCommitedAt()->format('Y-m-d H:i:s'));
    }

    public function testIsGettingCommit(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $commit = $commandLine->getCommit($repository, 'd471ea0b4d78d5296f7c266161ba79f1f0be4927');

        $this->assertEquals('d471ea0b4d78d5296f7c266161ba79f1f0be4927', $commit->getHash());
        $this->assertEquals('Fixed mm.', $commit->getSubject());
        $this->assertInstanceOf(Person::class, $commit->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit->getAuthor()->getName());
        $this->assertEquals('2016-11-24 10:30:04', $commit->getCommitedAt()->format('Y-m-d H:i:s'));
    }

    public function testIsGettingSpecificCommits(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $commits = $commandLine->getSpecificCommits($repository, [
            'd471ea0b4d78d5296f7c266161ba79f1f0be4927',
            '4447d3262dcd2ec2a122813ae6dcb64b4941a305',
        ]);

        $commit1 = $commits['d471ea0b4d78'];
        $this->assertEquals('d471ea0b4d78d5296f7c266161ba79f1f0be4927', $commit1->getHash());
        $this->assertEquals('Fixed mm.', $commit1->getSubject());
        $this->assertInstanceOf(Person::class, $commit1->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit1->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit1->getAuthor()->getName());
        $this->assertEquals('2016-11-24 10:30:04', $commit1->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit2 = $commits['4447d3262dcd'];
        $this->assertEquals('4447d3262dcd2ec2a122813ae6dcb64b4941a305', $commit2->getHash());
        $this->assertEquals('Added mm.', $commit2->getSubject());
        $this->assertInstanceOf(Person::class, $commit2->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit2->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit2->getAuthor()->getName());
        $this->assertEquals('2016-11-24 10:28:56', $commit2->getCommitedAt()->format('Y-m-d H:i:s'));
    }

    public function testIsGettingOnlyTheRequestedSpecificCommits(): void
    {
        $commandLine = new CommandLine();
        $commits = $commandLine->getSpecificCommits(new Repository(self::FIXTURE_REPO), [
            'e88dc2aa0e74b10445f92de34d2a61d274a919fe',
            '4447d3262dcd2ec2a122813ae6dcb64b4941a305',
            '7bc72b056e7c13b3d7a2f8fdb2d3fbb5556a7ec2',
        ]);

        $this->assertEqualsCanonicalizing(['e88dc2aa0e74', '4447d3262dcd', '7bc72b056e7c'], array_keys($commits));
    }

    public function testIsGettingFileNamesInCommitDiffs(): void
    {
        $commandLine = new CommandLine();
        $commit = $commandLine->getCommit(new Repository(self::FIXTURE_REPO), 'd471ea0b4d78');

        $this->assertEquals(['mm/cma.c'], array_map(fn ($file) => $file->getName(), $commit->getDiffs()));
    }

    public function testIsTreatingBranchNamesAsLiteralInCommits(): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'Test', 'test@example.com', "first\n");
        $this->hg(['branch', '--quiet', 'we"ird) or all() or ("x'], $path);
        $this->commit($path, 'b.txt', 'Test', 'test@example.com', "second\n");

        $repository = new Repository($path);
        $commandLine = new CommandLine();
        $branch = 'we"ird) or all() or ("x';
        $subjects = fn (array $commits): array => array_map(fn ($commit) => trim($commit->getSubject()), array_values($commits));

        $this->assertEquals(['second'], $subjects($commandLine->getCommits($repository, $branch)));
        $this->assertEquals(['second'], $subjects($commandLine->getCommitsFromPath($repository, 'b.txt', $branch)));
        $this->assertEquals(['second'], $subjects($commandLine->searchCommits($repository, new Criteria(), $branch)));
    }

    public function testIsGettingBlame(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $blame = $commandLine->getBlame($repository, 'master', 'mm/cma.c');

        $this->assertInstanceOf(Blame::class, $blame);
        $this->assertEquals('4447d3262dcd2ec2a122813ae6dcb64b4941a305', $blame->getAnnotatedLines()[90]->getCommit()->getHash());
        $this->assertEquals("\tstruct zone *zone;", $blame->getAnnotatedLines()[90]->getContents());
    }

    public function testIsGettingBlob(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);

        $commandLine = new CommandLine();
        $blob = $commandLine->getBlob($repository, 'master', 'mm/cma.h');

        $this->assertInstanceOf(Blob::class, $blob);
        $this->assertMatchesRegularExpression('/#ifdef CONFIG_CMA_DEBUGFS/', $blob->getContents());
    }

    public function testIsNotSwitchingRepositoryThroughOptionLikePath(): void
    {
        $public = $this->createTemporaryRepository();
        $this->commit($public, 'a.txt', 'Public', 'public@example.com', "public history\n");
        $secret = $this->createTemporaryRepository();
        $this->commit($secret, 'a.txt', 'Secret', 'secret@example.com', "secret history\n");

        $commandLine = new CommandLine();

        $this->assertSame([], $commandLine->getCommitsFromPath(new Repository($public), sprintf('-R%s', $secret), 'default'));
    }

    public function testIsReadingFileWithOptionLikeName(): void
    {
        $path = $this->createTemporaryRepository();
        file_put_contents(sprintf('%s/-q', $path), "dashed\n");
        $this->hg(['add', '--', '-q'], $path);
        $this->hg(['commit', '--config', 'ui.username=A <a@example.com>', '-m', 'dashed file'], $path);

        $repository = new Repository($path);
        $commandLine = new CommandLine();

        $this->assertEquals("dashed\n", $commandLine->getBlob($repository, 'tip', '-q')->getContents());
        $this->assertEquals('dashed', $commandLine->getBlame($repository, 'tip', '-q')->getAnnotatedLines()[0]->getContents());
    }

    public function testIsSearchingForOptionLikeMessageWithoutRunningIt(): void
    {
        $path = $this->createTemporaryRepository();
        $marker = $path.'/injected';
        $payload = sprintf('--config=alias.log=!touch %s', $marker);
        $this->commit($path, 'a.txt', 'A', 'a@example.com', $payload);

        $criteria = new Criteria();
        $criteria->setMessage($payload);

        $commits = (new CommandLine())->searchCommits(new Repository($path), $criteria, 'default');

        $this->assertFileDoesNotExist($marker);
        $this->assertCount(1, $commits);
        $this->assertSame($payload, reset($commits)->getSubject());
    }

    public function testIsSearchingForOptionLikeAuthorWithoutRunningIt(): void
    {
        $path = $this->createTemporaryRepository();
        $marker = $path.'/injected';
        $payload = sprintf('--config=alias.log=!touch %s', $marker);
        $this->commit($path, 'a.txt', $payload, 'a@example.com', 'init');

        $criteria = new Criteria();
        $criteria->setAuthor($payload);

        $commits = (new CommandLine())->searchCommits(new Repository($path), $criteria, 'default');

        $this->assertFileDoesNotExist($marker);
        $this->assertCount(1, $commits);
        $this->assertSame('init', reset($commits)->getSubject());
    }

    public function testIsNotRunningCommandThroughOptionLikeHash(): void
    {
        $path = $this->createTemporaryRepository();
        $marker = $path.'/injected';
        $this->commit($path, 'a.txt', 'A', 'a@example.com', 'init');

        try {
            (new CommandLine())->getBlob(new Repository($path), sprintf('--config=alias.cat=!touch %s', $marker), 'a.txt');
            $this->fail('Expected CommandException');
        } catch (CommandException) {
        }

        $this->assertFileDoesNotExist($marker);
    }

    public function testIsNotReadingServerFileThroughPatternLikePath(): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'A', 'a@example.com', 'init');
        file_put_contents($path.'/patterns', "a.txt\n");

        $repository = new Repository($path);
        $commandLine = new CommandLine();
        $pattern = sprintf('listfile:%s/patterns', $path);

        $this->assertSame([], $commandLine->getCommitsFromPath($repository, $pattern, 'default'));

        $reads = [
            [fn () => $commandLine->getBlob($repository, 'tip', $pattern), 'no such file in rev'],
            [fn () => $commandLine->getBlame($repository, 'tip', $pattern), 'no such file in rev'],
            [fn () => $commandLine->archive($repository, 'tar', 'tip', $pattern), 'no files match the archive pattern'],
        ];

        foreach ($reads as [$read, $message]) {
            try {
                $read();
                $this->fail(sprintf('Expected CommandException with "%s"', $message));
            } catch (CommandException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public function testIsReadingTargetOfSymlinksWithOptionOrPatternLikeNames(): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'A', 'a@example.com', 'init');
        symlink('dashed-target', $path.'/--verbose');
        symlink('pattern-target', $path.'/re:a.txt');
        $this->hg(['add', '--', 'path:--verbose', 'path:re:a.txt'], $path);
        $this->hg(['commit', '--config', 'ui.username=A <a@example.com>', '-m', 'links'], $path);

        $targets = [];

        foreach ((new CommandLine())->getTree(new Repository($path))->getChildren() as $child) {
            if ($child instanceof Symlink) {
                $targets[$child->getName()] = $child->getTarget();
            }
        }

        ksort($targets);

        $this->assertSame(['--verbose' => 'dashed-target', 're:a.txt' => 'pattern-target'], $targets);
    }

    #[DataProvider('getWorkingDirectoryRevisions')]
    public function testIsNotReadingUncommittedFiles(string $hash): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'A', 'a@example.com', 'init');
        file_put_contents($path.'/.env', "untracked\n");

        $this->expectException(CommandException::class);
        $this->expectExceptionMessage('empty revision set');

        (new CommandLine())->getBlob(new Repository($path), $hash, '.env');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function getWorkingDirectoryRevisions(): array
    {
        return [
            'hash' => ['ffffffffffffffffffffffffffffffffffffffff'],
            'number' => ['2147483647'],
        ];
    }

    public function testIsNotEvaluatingRevisionAsExpression(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);
        $commandLine = new CommandLine();
        $hash = 'first(all())';

        $reads = [
            'tree' => fn () => $commandLine->getTree($repository, $hash),
            'recursive tree' => fn () => $commandLine->getRecursiveTree($repository, $hash),
            'commit' => fn () => $commandLine->getCommit($repository, $hash),
            'blame' => fn () => $commandLine->getBlame($repository, $hash, 'test.json'),
            'blob' => fn () => $commandLine->getBlob($repository, $hash, 'test.json'),
            'archive' => fn () => $commandLine->archive($repository, 'tar', $hash),
        ];

        foreach ($reads as $name => $read) {
            try {
                $read();
                $this->fail(sprintf('Expected CommandException from %s', $name));
            } catch (CommandException $exception) {
                $this->assertStringContainsString("unknown revision 'first(all())'", $exception->getMessage());
            }
        }
    }

    public function testIsResolvingAncestorSuffixes(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);
        $commandLine = new CommandLine();

        $this->assertSame('d471ea0b4d78d5296f7c266161ba79f1f0be4927', $commandLine->getCommit($repository, 'tip^')->getHash());
        $this->assertSame('4447d3262dcd2ec2a122813ae6dcb64b4941a305', $commandLine->getCommit($repository, 'tip~2')->getHash());
    }

    public function testIsSearchingCommitsFromDate(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);
        $criteria = new Criteria();
        $criteria->setFrom(new Carbon('2016-11-24'));

        $commandLine = new CommandLine();
        $commits = $commandLine->searchCommits($repository, $criteria);
        $this->assertCount(3, $commits);

        $commit1 = $commits['5ea48553c4df'];
        $this->assertEquals('5ea48553c4dfbba5ee51189bb5a145f75db4b425', $commit1->getHash());
        $this->assertEquals('update tags', $commit1->getSubject());
        $this->assertInstanceOf(Person::class, $commit1->getAuthor());
        $this->assertEquals('convert-repo', $commit1->getAuthor()->getEmail());
        $this->assertEquals('convert-repo', $commit1->getAuthor()->getName());
        $this->assertEquals('2017-12-29 22:08:29', $commit1->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit2 = $commits['d471ea0b4d78'];
        $this->assertEquals('d471ea0b4d78d5296f7c266161ba79f1f0be4927', $commit2->getHash());
        $this->assertEquals('Fixed mm.', $commit2->getSubject());
        $this->assertInstanceOf(Person::class, $commit2->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit2->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit2->getAuthor()->getName());
        $this->assertEquals('2016-11-24 10:30:04', $commit2->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit3 = $commits['4447d3262dcd'];
        $this->assertEquals('4447d3262dcd2ec2a122813ae6dcb64b4941a305', $commit3->getHash());
        $this->assertEquals('Added mm.', $commit3->getSubject());
        $this->assertInstanceOf(Person::class, $commit3->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit3->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit3->getAuthor()->getName());
        $this->assertEquals('2016-11-24 10:28:56', $commit3->getCommitedAt()->format('Y-m-d H:i:s'));
    }

    public function testIsSearchingCommitsToDate(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);
        $criteria = new Criteria();
        $criteria->setTo(new Carbon('2016-11-24'));

        $commandLine = new CommandLine();
        $commits = $commandLine->searchCommits($repository, $criteria);
        $this->assertCount(5, $commits);

        $commit1 = $commits['828cda676385'];
        $this->assertEquals('828cda676385bf21433a1c313c1b3bb84ef87232', $commit1->getHash());
        $this->assertEquals('Added symlink.', $commit1->getSubject());
        $this->assertInstanceOf(Person::class, $commit1->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit1->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit1->getAuthor()->getName());
        $this->assertEquals('2016-11-23 15:55:30', $commit1->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit2 = $commits['7bc72b056e7c'];
        $this->assertEquals('7bc72b056e7c13b3d7a2f8fdb2d3fbb5556a7ec2', $commit2->getHash());
        $this->assertEquals('Added symlink.', $commit2->getSubject());
        $this->assertInstanceOf(Person::class, $commit2->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit2->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit2->getAuthor()->getName());
        $this->assertEquals('2016-11-23 15:55:07', $commit2->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit3 = $commits['8acbca7fcefa'];
        $this->assertEquals('8acbca7fcefa3029c29d6a3eb4a676e607a73c81', $commit3->getHash());
        $this->assertEquals('Added new config.', $commit3->getSubject());
        $this->assertInstanceOf(Person::class, $commit3->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit3->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit3->getAuthor()->getName());
        $this->assertEquals('2016-11-23 13:19:02', $commit3->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit4 = $commits['bf6c7defa0f2'];
        $this->assertEquals('bf6c7defa0f269df1389cef460c98ea18e007a8d', $commit4->getHash());
        $this->assertEquals('Added function call.', $commit4->getSubject());
        $this->assertInstanceOf(Person::class, $commit4->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit4->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit4->getAuthor()->getName());
        $this->assertEquals('2016-11-23 13:18:18', $commit4->getCommitedAt()->format('Y-m-d H:i:s'));

        $commit5 = $commits['e88dc2aa0e74'];
        $this->assertEquals('e88dc2aa0e74b10445f92de34d2a61d274a919fe', $commit5->getHash());
        $this->assertEquals('Initial commit.', $commit5->getSubject());
        $this->assertInstanceOf(Person::class, $commit5->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit5->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit5->getAuthor()->getName());
        $this->assertEquals('2016-11-23 13:17:29', $commit5->getCommitedAt()->format('Y-m-d H:i:s'));
    }

    public function testIsSearchingCommitsByAuthor(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);
        $criteria = new Criteria();
        $criteria->setAuthor('convert-repo');

        $commandLine = new CommandLine();
        $commits = $commandLine->searchCommits($repository, $criteria);
        $this->assertCount(1, $commits);

        $commit1 = $commits['5ea48553c4df'];
        $this->assertEquals('5ea48553c4dfbba5ee51189bb5a145f75db4b425', $commit1->getHash());
        $this->assertEquals('update tags', $commit1->getSubject());
        $this->assertInstanceOf(Person::class, $commit1->getAuthor());
        $this->assertEquals('convert-repo', $commit1->getAuthor()->getEmail());
        $this->assertEquals('convert-repo', $commit1->getAuthor()->getName());
        $this->assertEquals('2017-12-29 22:08:29', $commit1->getCommitedAt()->format('Y-m-d H:i:s'));
    }

    public function testIsSearchingCommitsByMessage(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);
        $criteria = new Criteria();
        $criteria->setMessage('Initial commit.');

        $commandLine = new CommandLine();
        $commits = $commandLine->searchCommits($repository, $criteria);
        $this->assertCount(1, $commits);

        $commit1 = $commits['e88dc2aa0e74'];
        $this->assertEquals('e88dc2aa0e74b10445f92de34d2a61d274a919fe', $commit1->getHash());
        $this->assertEquals('Initial commit.', $commit1->getSubject());
        $this->assertInstanceOf(Person::class, $commit1->getAuthor());
        $this->assertEquals('contact@klaussilveira.com', $commit1->getAuthor()->getEmail());
        $this->assertEquals('Klaus Silveira', $commit1->getAuthor()->getName());
        $this->assertEquals('2016-11-23 13:17:29', $commit1->getCommitedAt()->format('Y-m-d H:i:s'));
    }

    public function testIsArchivingZip(): void
    {
        $commandLine = new CommandLine();
        $archive = $commandLine->archive(new Repository(self::FIXTURE_REPO), 'zip', 'tip');
        $this->temporaryRepositories[] = dirname($archive);
        $this->assertFileExists($archive);

        $this->assertSame(['.hg_archival.txt', '.hgtags', 'mm/cma.c', 'mm/cma.h', 'old.json', 'src/index.php', 'src/test.php', 'test.json'], $this->getArchivedFiles($archive));
    }

    public function testIsArchivingZipWithPath(): void
    {
        $commandLine = new CommandLine();
        $archive = $commandLine->archive(new Repository(self::FIXTURE_REPO), 'zip', 'tip', 'mm');
        $this->temporaryRepositories[] = dirname($archive);
        $this->assertFileExists($archive);

        $this->assertSame(['mm/cma.c', 'mm/cma.h'], $this->getArchivedFiles($archive));
    }

    public function testIsArchivingTarball(): void
    {
        $commandLine = new CommandLine();
        $archive = $commandLine->archive(new Repository(self::FIXTURE_REPO), 'tar', 'tip');
        $this->temporaryRepositories[] = dirname($archive);
        $this->assertFileExists($archive);

        $archive = $commandLine->archive(new Repository(self::FIXTURE_REPO), 'tar.gz', 'tip');

        $this->temporaryRepositories[] = dirname($archive);
        $this->assertFileExists($archive);
    }

    public function testIsKeepingArchiveOfTraversingBranchInsideTemporaryDirectory(): void
    {
        $path = $this->createTemporaryRepository();
        $this->hg(['branch', '../escape'], $path);
        $this->commit($path, 'a.txt', 'A', 'a@example.com', 'init');

        $commandLine = new CommandLine();
        $archive = $commandLine->archive(new Repository($path), 'zip', '../escape');
        $this->temporaryRepositories[] = dirname($archive);
        $this->assertFileExists($archive);
        $this->assertFileDoesNotExist(dirname(sys_get_temp_dir()).'/escape.zip');
        $this->assertEquals('..-escape.zip', basename($archive));
        $this->assertEquals(sys_get_temp_dir(), dirname($archive, 2));
    }

    public function testIsParsingCommitsWithMarkupBreakingMetadata(): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'A & B ]]', 'a&b@example.com', "init & <item> ]]> </item>\n\nbody & <![CDATA[ ]]> </body>\n");

        $repository = new Repository($path);
        $commandLine = new CommandLine();
        $commits = $commandLine->getCommits($repository);

        $this->assertCount(1, $commits);

        $commit = reset($commits);
        $this->assertEquals('init & <item> ]]> </item>', $commit->getSubject());
        // Mercurial has no body-only keyword, so the body carries the full description
        $this->assertEquals("init & <item> ]]> </item>\n\nbody & <![CDATA[ ]]> </body>", trim($commit->getBody()));
        $this->assertEquals('A & B ]]', $commit->getAuthor()->getName());
        $this->assertEquals('a&b@example.com', $commit->getAuthor()->getEmail());
        $this->assertEquals('2016-11-23 13:17:29', $commit->getAuthoredAt()->format('Y-m-d H:i:s'));
        $this->assertEquals('2016-11-23 13:17:29', $commit->getCommitedAt()->format('Y-m-d H:i:s'));
    }

    public function testIsParsingCommitWithMarkupBreakingMetadataAndItsDiff(): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'A & B ]]', 'a&b@example.com', "init & <item> ]]> </item>\n");

        $repository = new Repository($path);
        $commandLine = new CommandLine();
        $commit = $commandLine->getCommit($repository);

        $this->assertEquals('init & <item> ]]> </item>', $commit->getSubject());
        $this->assertEquals('A & B ]]', $commit->getAuthor()->getName());
        $this->assertCount(1, $commit->getDiffs());
        $this->assertMatchesRegularExpression('/^diff --git a\/a.txt b\/a.txt/m', $commit->getRawDiffs());
    }

    public function testIsParsingCommitsWithMetadataCarryingFieldDelimiters(): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'Klaus Silveira', 'contact@klaussilveira.com', "Initial commit.\n");
        $this->commit($path, 'b.txt', "R\x1eS\x1fT", 'test@example.com', "injected \x1f 0123456789abcdef0123456789abcdef subject\n\ninjected \x1e deadbeefdeadbeefdeadbeefdeadbeef body\n");

        $repository = new Repository($path);
        $commandLine = new CommandLine();
        $commits = $commandLine->getCommits($repository);

        $this->assertCount(2, $commits);

        $initial = array_shift($commits);
        $this->assertEquals('Initial commit.', $initial->getSubject());
        $this->assertEquals('Klaus Silveira', $initial->getAuthor()->getName());
        $this->assertEquals('contact@klaussilveira.com', $initial->getAuthor()->getEmail());
        $this->assertEquals('2016-11-23 13:17:29', $initial->getAuthoredAt()->format('Y-m-d H:i:s'));

        $injected = array_shift($commits);
        $this->assertEquals("injected \x1f 0123456789abcdef0123456789abcdef subject", $injected->getSubject());
        $this->assertStringContainsString("injected \x1e deadbeefdeadbeefdeadbeefdeadbeef body", $injected->getBody());
        $this->assertEquals("R\x1eS\x1fT", $injected->getAuthor()->getName());
        $this->assertEquals('test@example.com', $injected->getAuthor()->getEmail());
        $this->assertEquals('2016-11-23 13:17:29', $injected->getAuthoredAt()->format('Y-m-d H:i:s'));
    }

    public function testIsParsingTagsWithMetadataCarryingFieldSeparators(): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'Klaus Silveira', 'contact@klaussilveira.com', "Initial commit.\n");
        $this->hg([
            '--config',
            'ui.username=a||b <evil@example.com>',
            'tag',
            '--date',
            self::COMMIT_DATE,
            '--message',
            'tagged',
            '1.0',
        ], $path);

        $repository = new Repository($path);
        $commandLine = new CommandLine();
        $tags = $commandLine->getTags($repository);

        $this->assertCount(2, $tags);

        $this->assertEquals('tip', $tags[0]->getName());
        $this->assertEquals('tagged', $tags[0]->getSubject());
        $this->assertEquals('a||b', $tags[0]->getAuthor()->getName());
        $this->assertEquals('evil@example.com', $tags[0]->getAuthor()->getEmail());
        $this->assertEquals('2016-11-23 13:17:29', $tags[0]->getAuthoredAt()->format('Y-m-d H:i:s'));

        $this->assertEquals('1.0', $tags[1]->getName());
        $this->assertEquals('Initial commit.', $tags[1]->getSubject());
        $this->assertEquals('Klaus Silveira', $tags[1]->getAuthor()->getName());
        $this->assertEquals('2016-11-23 13:17:29', $tags[1]->getAuthoredAt()->format('Y-m-d H:i:s'));
    }

    public function testIsParsingBranchesWithNamesCarryingFieldSeparators(): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'Klaus Silveira', 'contact@klaussilveira.com', "Initial commit.\n");
        $this->hg(['bookmark', 'a||b'], $path);

        $repository = new Repository($path);
        $commandLine = new CommandLine();
        $branches = $commandLine->getBranches($repository);

        $this->assertCount(1, $branches);
        $this->assertEquals('a||b', $branches[0]->getName());
        $this->assertEquals('Initial commit.', $branches[0]->getTarget()->getSubject());
    }

    public function testIsGettingGraphOfAllBranches(): void
    {
        $commandLine = new CommandLine();
        $commits = $commandLine->getGraph(new Repository(self::FIXTURE_REPO), 20);

        $graph = array_map(fn ($commit) => [$commit->getShortHash(), array_map(fn ($parent) => $parent->getShortHash(), $commit->getParents())], array_values($commits));

        $this->assertEquals([
            ['5ea48553c4df', ['d471ea0b4d78']],
            ['d471ea0b4d78', ['4447d3262dcd']],
            ['4447d3262dcd', ['828cda676385']],
            ['828cda676385', ['bf6c7defa0f2']],
            ['7bc72b056e7c', ['8acbca7fcefa']],
            ['8acbca7fcefa', ['bf6c7defa0f2']],
            ['bf6c7defa0f2', ['e88dc2aa0e74']],
            ['e88dc2aa0e74', []],
        ], $graph);
    }

    public function testIsGettingBothParentsOfMergeInGraph(): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'Test', 'test@example.com', "first\n");
        $this->commit($path, 'b.txt', 'Test', 'test@example.com', "second\n");
        $this->hg(['update', '--quiet', '0'], $path);
        $this->commit($path, 'c.txt', 'Test', 'test@example.com', "third\n");
        $this->hg(['merge', '--quiet', '1'], $path);
        $this->hg(['--config', 'ui.username=Test <test@example.com>', 'commit', '--message', 'merge'], $path);

        $commandLine = new CommandLine();
        $commits = array_values($commandLine->getGraph(new Repository($path), 10));

        $this->assertEquals('merge', $commits[0]->getSubject());
        $this->assertEquals(['third', 'second'], array_map(fn ($parent) => trim($commandLine->getCommit(new Repository($path), $parent->getHash())->getSubject()), $commits[0]->getParents()));
    }

    public function testIsGettingAheadBehind(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);
        $commandLine = new CommandLine();

        $this->assertEquals([2, 4], $commandLine->getAheadBehind($repository, 'master', 'feature/1.2-dev'));
        $this->assertEquals([4, 2], $commandLine->getAheadBehind($repository, 'feature/1.2-dev', 'master'));
        $this->assertEquals([0, 0], $commandLine->getAheadBehind($repository, 'master', 'master'));
    }

    public function testIsRejectingUnknownRevisionInAheadBehind(): void
    {
        $this->expectException(InvalidCommitException::class);

        $commandLine = new CommandLine();
        $commandLine->getAheadBehind(new Repository(self::FIXTURE_REPO), 'master', 'does-not-exist');
    }

    public function testIsTreatingRevisionsAsLiteralNames(): void
    {
        $path = $this->createTemporaryRepository();
        $this->commit($path, 'a.txt', 'Test', 'test@example.com', "first\n");
        $this->commit($path, 'b.txt', 'Test', 'test@example.com', "second\n");
        $this->hg(['bookmark', '--rev', '0', 'base'], $path);
        $this->hg(['bookmark', '--rev', '1', 'we"ird) or all() or ("x'], $path);

        $commandLine = new CommandLine();
        $commits = $commandLine->getCommitsBetween(new Repository($path), 'base', 'we"ird) or all() or ("x', 10);

        $this->assertEquals(['second'], array_map(fn ($commit) => trim($commit->getSubject()), array_values($commits)));
    }

    public function testIsGettingMergeBase(): void
    {
        $commandLine = new CommandLine();

        $this->assertEquals('bf6c7defa0f269df1389cef460c98ea18e007a8d', $commandLine->getMergeBase(new Repository(self::FIXTURE_REPO), 'master', 'feature/1.2-dev'));
    }

    public function testIsGettingCommitsBetween(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);
        $commandLine = new CommandLine();

        $ahead = $commandLine->getCommitsBetween($repository, 'master', 'feature/1.2-dev', 10);
        $behind = $commandLine->getCommitsBetween($repository, 'feature/1.2-dev', 'master', 10);

        $this->assertEquals(['Added symlink.', 'Added new config.'], array_map(fn ($commit) => $commit->getSubject(), array_values($ahead)));
        $this->assertEquals(['update tags', 'Fixed mm.', 'Added mm.', 'Added symlink.'], array_map(fn ($commit) => $commit->getSubject(), array_values($behind)));
        $this->assertCount(1, $commandLine->getCommitsBetween($repository, 'master', 'feature/1.2-dev', 1));
    }

    public function testIsGettingDiffBetween(): void
    {
        $commandLine = new CommandLine();
        $files = $commandLine->getDiffBetween(new Repository(self::FIXTURE_REPO), 'master', 'feature/1.2-dev');

        $this->assertEquals(['new.json', 'old.json'], array_map(fn ($file) => $file->getName(), $files));
    }

    public function testIsGettingForkPoint(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);
        $commandLine = new CommandLine();

        $this->assertEquals('bf6c7defa0f269df1389cef460c98ea18e007a8d', $commandLine->getForkPoint($repository, 'feature/1.2-dev', ['master']));
        $this->assertEquals('bf6c7defa0f269df1389cef460c98ea18e007a8d', $commandLine->getForkPoint($repository, 'master', ['feature/1.2-dev']));
        $this->assertNull($commandLine->getForkPoint($repository, 'feature/1.2-dev', []));
        $this->assertNull($commandLine->getForkPoint($repository, 'feature/1.2-dev', ['feature/1.2-dev']));
    }

    public function testIsGettingRefs(): void
    {
        $commandLine = new CommandLine();

        $this->assertEquals([
            ['type' => 'branch', 'name' => 'feature/1.2-dev', 'hash' => '7bc72b056e7c13b3d7a2f8fdb2d3fbb5556a7ec2'],
            ['type' => 'branch', 'name' => 'master', 'hash' => '5ea48553c4dfbba5ee51189bb5a145f75db4b425'],
            ['type' => 'tag', 'name' => 'tip', 'hash' => '5ea48553c4dfbba5ee51189bb5a145f75db4b425'],
            ['type' => 'tag', 'name' => '1.2', 'hash' => '8acbca7fcefa3029c29d6a3eb4a676e607a73c81'],
        ], $commandLine->getRefs(new Repository(self::FIXTURE_REPO)));
    }

    public function testIsGettingBranchesContainingCommit(): void
    {
        $repository = new Repository(self::FIXTURE_REPO);
        $commandLine = new CommandLine();

        $this->assertEquals(['feature/1.2-dev', 'master'], $commandLine->getBranchesContaining($repository, 'bf6c7defa0f269df1389cef460c98ea18e007a8d'));
        $this->assertEquals(['master'], $commandLine->getBranchesContaining($repository, 'd471ea0b4d78'));
    }

    public function testIsGettingHooksFromHgrc(): void
    {
        $path = $this->createTemporaryRepository();
        file_put_contents(sprintf('%s/.hg/hgrc', $path), implode("\n", [
            '[ui]',
            'username = Test',
            '[hooks]',
            'changegroup.notify = python:hgext.notify.hook',
            '# commented = ignored',
            'pretxncommit.check = ./check.sh',
            '  --strict',
            'priority.changegroup.notify = 10',
            '[paths]',
            'default = https://user:secret@example.com/repo',
            '',
        ]));

        $hooks = (new CommandLine())->getHooks(new Repository($path));

        $this->assertSame([
            ['changegroup.notify', 'python:hgext.notify.hook', true],
            ['pretxncommit.check', "./check.sh\n--strict", true],
        ], array_map(fn ($hook) => [$hook->getName(), $hook->getContents(), $hook->isActive()], $hooks));
    }

    public function testIsGettingNoHooksWithoutHgrc(): void
    {
        $this->assertSame([], (new CommandLine())->getHooks(new Repository($this->createTemporaryRepository())));
    }

    public function testIsGettingInfoWithoutSecrets(): void
    {
        $path = $this->createTemporaryRepository();
        file_put_contents(sprintf('%s/.hg/hgrc', $path), "[paths]\ndefault = https://user:secret@example.com/repo\nlocal = /srv/hg/repo\n");

        $info = (new CommandLine())->getInfo(new Repository($path));

        $this->assertSame(['default' => 'https://example.com/repo', 'local' => '/srv/hg/repo'], $info['remotes']);
        $this->assertSame([], $info['config']);
        $this->assertSame(['requirements' => 'dotencode, fncache, generaldelta, revlogv1, store'], (new CommandLine())->getInfo(new Repository(self::FIXTURE_REPO))['properties']);
    }

    public function testIsGettingSubrepos(): void
    {
        $path = $this->createTemporaryRepository();
        mkdir(sprintf('%s/lib', $path));
        $this->hg(['init', '.'], sprintf('%s/lib', $path));
        $this->commit(sprintf('%s/lib', $path), 'a.txt', 'Test', 'test@example.com', 'sub');

        $node = new Process(['hg', 'log', '-r', 'tip', '-T', '{node}'], sprintf('%s/lib', $path));
        $node->mustRun();

        file_put_contents(sprintf('%s/.hgsub', $path), "lib = https://user:secret@example.com/lib\n");
        $this->hg(['add', '.hgsub'], $path);
        $this->commit($path, 'b.txt', 'Test', 'test@example.com', 'parent');

        $commandLine = new CommandLine();

        $this->assertSame([
            ['path' => 'lib', 'url' => 'https://example.com/lib', 'hash' => $node->getOutput()],
        ], $commandLine->getSubmodules(new Repository($path)));
        $this->assertSame([], $commandLine->getSubmodules(new Repository(self::FIXTURE_REPO)));
    }

    public function testIsNotSupportingAttributesOrNotes(): void
    {
        $commandLine = new CommandLine();

        $this->assertSame([], $commandLine->getAttributes(new Repository(self::FIXTURE_REPO)));
        $this->assertSame([], $commandLine->getNotes(new Repository(self::FIXTURE_REPO), 'tip'));
    }

    /**
     * @return string[]
     */
    protected function getArchivedFiles(string $archive): array
    {
        $zip = new ZipArchive();
        $zip->open($archive);
        $files = [];

        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $name = (string) $zip->getNameIndex($index);

            if (!str_ends_with($name, '/')) {
                $files[] = substr($name, strlen('tip/'));
            }
        }

        sort($files);

        return $files;
    }

    protected function createTemporaryRepository(): string
    {
        $path = sys_get_temp_dir().'/gitlist-'.uniqid();
        mkdir($path);
        $this->temporaryRepositories[] = $path;

        $this->hg(['init', '.'], $path);

        return $path;
    }

    protected function commit(string $path, string $file, string $name, string $email, string $message): void
    {
        file_put_contents($path.'/'.$file, "contents\n");

        $this->hg(['add', $file], $path);
        $this->hg([
            '--config',
            sprintf('ui.username=%s <%s>', $name, $email),
            'commit',
            '--date',
            self::COMMIT_DATE,
            '--logfile',
            '-',
        ], $path, $message);
    }

    /**
     * @param string[] $command
     */
    protected function hg(array $command, string $path, ?string $input = null): void
    {
        $process = new Process([...['hg'], ...$command], $path, null, $input);
        $process->mustRun();
    }
}
