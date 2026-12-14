<?php

declare(strict_types=1);

namespace GitList\SCM\System\Mercurial;

use Carbon\CarbonImmutable;
use Exception;
use GitList\SCM\AnnotatedLine;
use GitList\SCM\AttributeRule;
use GitList\SCM\Blame;
use GitList\SCM\Blob;
use GitList\SCM\Branch;
use GitList\SCM\Commit;
use GitList\SCM\Commit\Criteria;
use GitList\SCM\Commit\Person;
use GitList\SCM\Diff\File;
use GitList\SCM\Diff\Parse;
use GitList\SCM\Exception\CommandException;
use GitList\SCM\Exception\InvalidCommitException;
use GitList\SCM\Hook;
use GitList\SCM\Item;
use GitList\SCM\RemoteUrl;
use GitList\SCM\Repository;
use GitList\SCM\Symlink;
use GitList\SCM\System;
use GitList\SCM\Tag;
use GitList\SCM\Tree;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class CommandLine implements System
{
    public const DEFAULT_TIMEOUT = 3600;

    public const COMMIT_FIELDS = [
        '{node}', '{node|short}', '{p1node}', '{p1node|short}', '{p1node}', '{p1node|short}',
        '{author|person}', '{author|email}', '{date|rfc822date}', '{author|person}', '{author|email}', '{date|rfc822date}',
        '{desc|firstline}', '{desc}',
    ];

    public const TAG_FIELDS = [
        '{tag}', '{node}', '{node|short}',
        '{author|person}', '{author|email}', '{date|rfc822date}', '{desc|firstline}',
    ];

    // Mercurial does not support ISO 8601 properly
    public const MERCURIAL_DATE_FORMAT = 'Y-m-d H:i:s';

    protected string $path;

    public function __construct(?string $path = null)
    {
        if (!$path) {
            $path = (new ExecutableFinder())->find('hg') ?? '/usr/bin/hg';
        }

        $this->path = $path;
    }

    public function isValidRepository(Repository $repository): bool
    {
        $path = $repository->getPath();

        return file_exists($path) && file_exists($path.'/.hg');
    }

    public function getDescription(Repository $repository): string
    {
        $path = $repository->getPath();

        if (file_exists($path.'/.hg/hgrc')) {
            $hgrc = parse_ini_file($path.'/.hg/hgrc', false, INI_SCANNER_RAW);

            if (is_array($hgrc) && isset($hgrc['description']) && is_string($hgrc['description'])) {
                return $hgrc['description'];
            }
        }

        return '';
    }

    public function getDefaultBranch(Repository $repository): string
    {
        return 'default';
    }

    /**
     * @return Branch[]
     */
    public function getBranches(Repository $repository): array
    {
        $delimiter = $this->generateSafeDelimiter();
        $output = $this->run(['heads', '-T', sprintf('{bookmarks}%s{node}\n', $delimiter)], $repository);
        $branchData = explode("\n", $output);
        $branches = [];

        foreach ($branchData as $branchItem) {
            if (empty($branchItem)) {
                continue;
            }

            $branchInfo = explode($delimiter, $branchItem);

            if (count($branchInfo) < 2) {
                continue;
            }

            $commit = $this->getCommit($repository, trim($branchInfo[1]));
            $branches[] = new Branch($repository, trim($branchInfo[0]), $commit);
        }

        return $branches;
    }

    /**
     * @return Tag[]
     */
    public function getTags(Repository $repository): array
    {
        $delimiter = $this->generateSafeDelimiter();
        $format = implode($delimiter, self::TAG_FIELDS);
        $output = $this->run(['tags', '-T', $format.'\n'], $repository);
        $tagData = explode("\n", $output);
        $tags = [];

        foreach ($tagData as $tagItem) {
            if (empty($tagItem)) {
                continue;
            }

            $tagInfo = explode($delimiter, $tagItem);

            if (count($tagInfo) < count(self::TAG_FIELDS)) {
                continue;
            }

            $author = new Person($tagInfo[3], $tagInfo[4]);
            $authoredAt = $this->parseDate($tagInfo[5]);
            $tag = new Tag($repository, $tagInfo[0], $author, $authoredAt);
            $tag->setTarget(new Commit($repository, $tagInfo[1], $tagInfo[2]));
            $tag->setSubject($tagInfo[6]);

            $tags[] = $tag;
        }

        return $tags;
    }

    public function getTree(Repository $repository, ?string $hash = 'tip'): Tree
    {
        $hash = $this->resolveHash($hash);
        $output = $this->run(['manifest', '-v', '--debug', '-r', $this->buildRevision($hash)], $repository);

        return $this->buildTree($repository, $hash, $output);
    }

    public function getRecursiveTree(Repository $repository, ?string $hash = 'tip'): Tree
    {
        $hash = $this->resolveHash($hash);
        $output = $this->run(['manifest', '-v', '--debug', '-r', $this->buildRevision($hash)], $repository);

        return $this->buildTree($repository, $hash, $output);
    }

    public function getPathTree(Repository $repository, string $path, ?string $hash = 'tip'): Tree
    {
        // Mercurial manifest doesn't seem to support path specification, so we filter here
        $tree = $this->getTree($repository, $hash);

        foreach ($tree->getChildren() as $child) {
            if (!$child instanceof Blob) {
                continue;
            }

            if (str_starts_with($child->getName() ?? '', $path)) {
                continue;
            }

            $tree->removeChild($child);
        }

        return $tree;
    }

    public function getCommit(Repository $repository, ?string $hash = 'tip'): Commit
    {
        $hash = $this->resolveHash($hash);
        $delimiter = $this->generateSafeDelimiter();
        $commitOutput = $this->run(['log', '-T', $this->getCommitFormat($delimiter), '-r', $this->buildRevision($hash)], $repository);
        $commits = $this->parseCommitsData($repository, $commitOutput, $delimiter);
        $commit = reset($commits);

        if (!$commit) {
            throw new InvalidCommitException($hash);
        }

        $diffOutput = $this->run(['diff', '--git', '--change', $this->buildRevision($hash)], $repository);
        $commit->setRawDiffs($diffOutput);

        $fileDiffs = (new Parse())->fromRawBlock($diffOutput);
        $commit->setDiffs($fileDiffs);

        return $commit;
    }

    /**
     * @return array<string, Commit>
     */
    public function getCommits(Repository $repository, ?string $hash = 'tip', int $page = 1, int $perPage = 10): array
    {
        $range = sprintf('limit(branch(%s), %d, %d)', $this->quoteRevision((string) $hash), $perPage, ($page - 1) * $perPage);

        $delimiter = $this->generateSafeDelimiter();
        $output = $this->run([
            'log',
            '-T',
            $this->getCommitFormat($delimiter),
            '-r',
            $range,
        ], $repository);

        return $this->parseCommitsData($repository, $output, $delimiter);
    }

    /**
     * @return array<string, Commit>
     */
    public function getCommitsFromPath(Repository $repository, string $path, ?string $hash = 'tip', int $page = 1, int $perPage = 10): array
    {
        $range = sprintf('limit(branch(%s), %d, %d)', $this->quoteRevision((string) $hash), $perPage, ($page - 1) * $perPage);

        $delimiter = $this->generateSafeDelimiter();
        $output = $this->run([
            'log',
            '-T',
            $this->getCommitFormat($delimiter),
            '-r',
            $range,
            '--',
            './'.$path,
        ], $repository);

        return $this->parseCommitsData($repository, $output, $delimiter);
    }

    /**
     * @param string[] $hashes
     *
     * @return array<string, Commit>
     */
    public function getSpecificCommits(Repository $repository, array $hashes): array
    {
        $delimiter = $this->generateSafeDelimiter();
        $output = $this->run(['log', '-T', $this->getCommitFormat($delimiter), '-r', implode(' + ', array_map(fn (string $hash): string => $this->quoteRevision($hash), $hashes))], $repository);

        return $this->parseCommitsData($repository, $output, $delimiter);
    }

    public function getBlame(Repository $repository, string $hash, string $path): Blame
    {
        $output = $this->run(['annotate', '-cv', '-r', $this->buildRevision($hash), '--', './'.$path], $repository);
        $blameLines = explode(PHP_EOL, $output);
        $annotatedLines = [];
        $commits = [];

        foreach ($blameLines as $blameLine) {
            if (empty($blameLine)) {
                continue;
            }

            $commit = substr($blameLine, 0, 12);
            $line = substr($blameLine, 14);

            $commits[] = $commit;
            $annotatedLines[] = [
                'commit' => $commit,
                'line' => $line,
            ];
        }

        $blame = new Blame($path, $hash);
        $commits = $this->getSpecificCommits($repository, array_unique($commits));

        foreach ($annotatedLines as $annotatedLine) {
            $commit = $commits[$annotatedLine['commit']];
            $blame->addAnnotatedLine(new AnnotatedLine($commit, $annotatedLine['line']));
        }

        return $blame;
    }

    public function getBlob(Repository $repository, string $hash, string $path): Blob
    {
        $output = $this->run(['cat', '-r', $this->buildRevision($hash), '--', './'.$path], $repository);
        $blob = new Blob($repository, $hash);
        $blob->setName(basename($path));
        $blob->setContents($output);

        return $blob;
    }

    /**
     * @return array<string, Commit>
     */
    public function searchCommits(Repository $repository, Criteria $criteria, ?string $hash = 'tip'): array
    {
        $delimiter = $this->generateSafeDelimiter();
        $command = ['log', '-T', $this->getCommitFormat($delimiter)];
        $commits = [];

        if ($criteria->getFrom() && $criteria->getTo()) {
            $command[] = '--date';
            $command[] = sprintf(
                '%s to %s',
                $criteria->getFrom()->format(self::MERCURIAL_DATE_FORMAT),
                $criteria->getTo()->format(self::MERCURIAL_DATE_FORMAT)
            );
        }

        if ($criteria->getFrom() && !$criteria->getTo()) {
            $command[] = '--date';
            $command[] = '>'.$criteria->getFrom()->format(self::MERCURIAL_DATE_FORMAT);
        }

        if (!$criteria->getFrom() && $criteria->getTo()) {
            $command[] = '--date';
            $command[] = '<'.$criteria->getTo()->format(self::MERCURIAL_DATE_FORMAT);
        }

        if ($criteria->getAuthor()) {
            $command[] = '--user';
            $command[] = $criteria->getAuthor();
        }

        if ($criteria->getMessage()) {
            $command[] = '--keyword';
            $command[] = $criteria->getMessage();
        }

        $command[] = '-r';
        $command[] = sprintf('sort(branch(%s), -date)', $this->quoteRevision((string) $hash));
        $output = $this->run($command, $repository);
        $commits += $this->parseCommitsData($repository, $output, $delimiter);

        return $commits;
    }

    public function archive(Repository $repository, string $format, string $hash, string $path = ''): string
    {
        $destination = $this->createArchiveDestination($hash, $format);

        try {
            $this->run(['archive', '-r', $this->buildRevision($hash), '-I', 'path:'.$path, $destination], $repository);
        } catch (CommandException $exception) {
            if (file_exists($destination)) {
                unlink($destination);
            }

            rmdir(dirname($destination));

            throw $exception;
        }

        return $destination;
    }

    /**
     * @return array<string, Commit>
     */
    public function getGraph(Repository $repository, int $limit): array
    {
        $fields = self::COMMIT_FIELDS;
        $fields[4] = '{p1node} {p2node}';
        $fields[5] = '{p1node|short} {p2node|short}';

        $delimiter = $this->generateSafeDelimiter();
        $output = $this->run(['log', '-l', (string) $limit, '-T', sprintf('%s%s', implode($delimiter, $fields), $delimiter)], $repository);
        $commits = $this->parseCommitsData($repository, $output, $delimiter);

        foreach ($commits as $commit) {
            $parents = array_filter($commit->getParents(), fn (Item $parent): bool => '' !== trim($parent->getHash(), '0'));
            $commit->clearParents();

            foreach ($parents as $parent) {
                $commit->addParent($parent);
            }
        }

        return $commits;
    }

    /**
     * @return array{int, int}
     */
    public function getAheadBehind(Repository $repository, string $base, string $head): array
    {
        $base = $this->quoteRevision($base);
        $head = $this->quoteRevision($head);

        try {
            $ahead = $this->run(['log', '-r', sprintf('only(%s, %s)', $head, $base), '-T', '.'], $repository);
            $behind = $this->run(['log', '-r', sprintf('only(%s, %s)', $base, $head), '-T', '.'], $repository);
        } catch (CommandException) {
            throw new InvalidCommitException(sprintf('%s...%s', $base, $head));
        }

        return [strlen($ahead), strlen($behind)];
    }

    public function getMergeBase(Repository $repository, string $base, string $head): ?string
    {
        $revision = sprintf('ancestor(%s, %s)', $this->quoteRevision($base), $this->quoteRevision($head));
        $output = trim($this->run(['log', '-r', $revision, '-T', '{node}'], $repository));

        return '' === $output ? null : $output;
    }

    /**
     * @return array<string, Commit>
     */
    public function getCommitsBetween(Repository $repository, string $base, string $head, int $limit): array
    {
        $revision = sprintf('reverse(only(%s, %s))', $this->quoteRevision($head), $this->quoteRevision($base));

        $delimiter = $this->generateSafeDelimiter();
        $output = $this->run(['log', '-l', (string) $limit, '-T', $this->getCommitFormat($delimiter), '-r', $revision], $repository);

        return $this->parseCommitsData($repository, $output, $delimiter);
    }

    /**
     * @return File[]
     */
    public function getDiffBetween(Repository $repository, string $base, string $head): array
    {
        $head = $this->quoteRevision($head);
        $from = sprintf('ancestor(%s, %s)', $this->quoteRevision($base), $head);

        $output = $this->run(['diff', '--git', '-r', $from, '-r', $head], $repository);

        return (new Parse())->fromRawBlock($output);
    }

    /**
     * @param string[] $excluded
     */
    public function getForkPoint(Repository $repository, string $head, array $excluded): ?string
    {
        $head = $this->quoteRevision($head);
        $excluded = array_map(fn (string $branch): string => $this->quoteRevision($branch), array_filter($excluded));
        $unique = $excluded ? sprintf('only(%s, %s)', $head, implode(' + ', $excluded)) : sprintf('::%s', $head);

        $output = trim($this->run(['log', '-r', sprintf('p1(min(%s))', $unique), '-T', '{node}'], $repository));

        return '' === $output ? null : $output;
    }

    /**
     * @return string[]
     */
    public function getBranchesContaining(Repository $repository, string $hash): array
    {
        $revision = sprintf('head() and bookmark() and descendants(%s)', $this->quoteRevision($hash));
        $output = $this->run(['log', '-r', $revision, '-T', "{join(bookmarks, '\\n')}\\n"], $repository);

        return array_values(array_filter(explode("\n", trim($output))));
    }

    /**
     * @return list<array{type: string, name: string, hash: string}>
     */
    public function getRefs(Repository $repository): array
    {
        $refs = [];

        foreach (['branch' => ['bookmarks', '{bookmark}\0{node}\n'], 'tag' => ['tags', '{tag}\0{node}\n']] as $type => [$command, $template]) {
            foreach (array_filter(explode("\n", $this->run([$command, '-T', $template], $repository))) as $line) {
                [$name, $hash] = explode("\0", $line);
                $refs[] = ['type' => $type, 'name' => $name, 'hash' => $hash];
            }
        }

        return $refs;
    }

    /**
     * @return Hook[]
     */
    public function getHooks(Repository $repository): array
    {
        $hgrc = sprintf('%s/.hg/hgrc', $repository->getPath());
        $hooks = [];

        foreach ($this->getConfigSection($hgrc, 'hooks') as $name => $command) {
            if (str_starts_with($name, 'priority.')) {
                continue;
            }

            $hooks[] = new Hook($name, $command, true, false, CarbonImmutable::createFromTimestamp((int) filemtime($hgrc)));
        }

        return $hooks;
    }

    /**
     * @return AttributeRule[]
     */
    public function getAttributes(Repository $repository, ?string $hash = 'tip', ?string $path = null): array
    {
        return [];
    }

    /**
     * @return array{properties: array<string, string|int|bool>, remotes: array<string, string>, config: array<string, string>}
     */
    public function getInfo(Repository $repository): array
    {
        $requires = sprintf('%s/.hg/requires', $repository->getPath());
        $remotes = [];

        foreach ($this->getConfigSection(sprintf('%s/.hg/hgrc', $repository->getPath()), 'paths') as $name => $url) {
            $remotes[$name] = RemoteUrl::redact($url);
        }

        return [
            'properties' => [
                'requirements' => is_file($requires) ? implode(', ', array_filter(file($requires, FILE_IGNORE_NEW_LINES) ?: [])) : '',
            ],
            'remotes' => $remotes,
            'config' => [],
        ];
    }

    /**
     * @return list<array{path: string, url: string, hash: ?string}>
     */
    public function getSubmodules(Repository $repository, ?string $hash = 'tip'): array
    {
        $hash = $this->resolveHash($hash);

        try {
            $sources = $this->run(['cat', '-r', $this->buildRevision($hash), '.hgsub'], $repository);
            $states = $this->run(['cat', '-r', $this->buildRevision($hash), '.hgsubstate'], $repository);
        } catch (CommandException) {
            return [];
        }

        $pinned = [];

        foreach (explode("\n", $states) as $line) {
            if (preg_match('/^([0-9a-f]+) (.+)$/', $line, $matches)) {
                $pinned[$matches[2]] = $matches[1];
            }
        }

        $submodules = [];

        foreach (explode("\n", $sources) as $line) {
            if (!preg_match('/^([^=#;\[\s][^=]*?)\s*=\s*(.+?)\s*$/', $line, $matches)) {
                continue;
            }

            $submodules[] = [
                'path' => $matches[1],
                'url' => RemoteUrl::redact($matches[2]),
                'hash' => $pinned[$matches[1]] ?? null,
            ];
        }

        return $submodules;
    }

    /**
     * @return array<string, string>
     */
    public function getNotes(Repository $repository, string $hash): array
    {
        return [];
    }

    /**
     * @return array<string, string>
     */
    protected function getConfigSection(string $file, string $section): array
    {
        if (!is_file($file)) {
            return [];
        }

        $entries = [];
        $current = null;
        $key = null;

        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\[([^\]]+)\]/', $line, $matches)) {
                $current = trim($matches[1]);
                $key = null;

                continue;
            }

            if ($current !== $section || preg_match('/^\s*[#;]/', $line)) {
                continue;
            }

            if (null !== $key && preg_match('/^\s+\S/', $line)) {
                $entries[$key] = sprintf("%s\n%s", $entries[$key], trim($line));

                continue;
            }

            if (preg_match('/^([^=\s][^=]*?)\s*=\s*(.*)$/', $line, $matches)) {
                $key = $matches[1];
                $entries[$key] = $matches[2];
            }
        }

        return $entries;
    }

    protected function quoteRevision(string $revision): string
    {
        return sprintf('"%s"', addcslashes($revision, '\\"'));
    }

    protected function buildRevision(string $hash): string
    {
        $name = (string) preg_replace('/[\^~][\^~\d]*$/', '', $hash);

        return sprintf('(%s%s) - wdir()', $this->quoteRevision($name), substr($hash, strlen($name)));
    }

    protected function createArchiveDestination(string $hash, string $format): string
    {
        $directory = sprintf('%s/gitlist-%s', sys_get_temp_dir(), bin2hex(random_bytes(16)));

        if (!mkdir($directory, 0o700)) {
            throw new CommandException(sprintf('Unable to create archive directory %s', $directory));
        }

        return sprintf('%s/%s.%s', $directory, str_replace(['/', '\\'], '-', $hash), $format);
    }

    protected function resolveHash(?string $hash): string
    {
        return $hash ?? 'tip';
    }

    /**
     * @param string[] $command
     */
    protected function run(array $command, ?Repository $repository = null): string
    {
        array_unshift($command, $this->path);

        $process = new Process($command, null, ['HGPLAIN' => '+strictflags']);
        $process->setTimeout(self::DEFAULT_TIMEOUT);

        if ($repository) {
            $process->setWorkingDirectory($repository->getPath());
        }

        try {
            $process->mustRun();
        } catch (ProcessFailedException $exception) {
            throw new CommandException($exception->getProcess()->getErrorOutput());
        }

        return $process->getOutput();
    }

    protected function getCommitFormat(string $delimiter): string
    {
        return implode($delimiter, self::COMMIT_FIELDS).$delimiter;
    }

    /**
     * @return non-empty-string
     */
    protected function generateSafeDelimiter(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @param non-empty-string $delimiter
     *
     * @return array<string, Commit>
     */
    protected function parseCommitsData(Repository $repository, string $input, string $delimiter): array
    {
        $fieldCount = count(self::COMMIT_FIELDS);
        $records = array_chunk(explode($delimiter, $input), $fieldCount);
        $commits = [];

        foreach ($records as $fields) {
            if (count($fields) < $fieldCount) {
                continue;
            }

            $commit = $this->buildCommit($repository, $fields);
            $commits[(string) $commit->getShortHash()] = $commit;
        }

        return $commits;
    }

    /**
     * @param string[] $fields
     */
    protected function buildCommit(Repository $repository, array $fields): Commit
    {
        [
            $hash,
            $shortHash,
            $tree,
            $shortTree,
            $parents,
            $shortParents,
            $author,
            $authorEmail,
            $authorDate,
            $commiter,
            $commiterEmail,
            $commiterDate,
            $subject,
            $body,
        ] = $fields;

        $commit = new Commit($repository, $hash, $shortHash);
        $commit->setTree(new Tree($repository, $tree, $shortTree));

        $shortParents = explode(' ', $shortParents);
        foreach (explode(' ', $parents) as $key => $parent) {
            $commit->addParent(new Commit($repository, $parent, $shortParents[$key] ?? null));
        }

        $commit->setSubject($subject);
        $commit->setBody($body);
        $commit->setAuthor(new Person($author, $authorEmail));
        $commit->setAuthoredAt($this->parseDate($authorDate));
        $commit->setCommiter(new Person($commiter, $commiterEmail));
        $commit->setCommitedAt($this->parseDate($commiterDate));

        return $commit;
    }

    protected function parseDate(string $date): CarbonImmutable
    {
        try {
            return new CarbonImmutable($date);
        } catch (Exception) {
            return CarbonImmutable::createFromTimestamp(0);
        }
    }

    protected function buildTree(Repository $repository, string $hash, string $output): Tree
    {
        $lines = explode("\n", $output);
        $root = new Tree($repository, $hash);

        foreach ($lines as $line) {
            if (empty($line)) {
                continue;
            }

            $file = preg_split('/[\s]+/', $line, 4);

            if (false === $file) {
                continue;
            }

            if ('.hgtags' == $file[2]) {
                continue;
            }

            if ('@' == $file[2]) {
                $symlinkTarget = $this->run(['cat', '-r', $this->buildRevision($hash), '--', './'.$file[3]], $repository);
                $symlink = new Symlink($repository, $file[0]);
                $symlink->setMode($file[1]);
                $symlink->setName($file[3]);
                $symlink->setSize(0);
                $symlink->setTarget($symlinkTarget);
                $root->addChild($symlink);

                continue;
            }

            $blob = new Blob($repository, $file[0]);
            $blob->setMode($file[1]);
            $blob->setName($file[2]);
            $blob->setSize(0);
            $root->addChild($blob);
        }

        return $root;
    }
}
