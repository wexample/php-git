<?php

namespace Wexample\PhpGit\Class;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Reads where a git repository stands, and never gets in the way of anything.
 *
 * Built to be asked often by something that is only looking — a page showing
 * where a repository stands: git is run with no optional lock, so a status
 * never writes the index a commit is about to take; every call has a deadline
 * past which git is killed; and any failure answers null rather than a guess.
 * On a slow disk — a repository mounted into Docker from Windows — that is the
 * difference between a late answer and a stuck page.
 */
final readonly class GitRepositoryReader
{
    /** Seconds a single git call may take before it is killed. */
    private const int TIMEOUT = 10;

    /**
     * The branch checked out (or the short hash of a detached HEAD), the full
     * hash of that commit, and how many paths differ from it, untracked ones
     * included — in one call.
     *
     * @return array{branch: string, head: string|null, changes: int}|null
     */
    public function status(string $repository): ?array
    {
        $output = $this->git($repository, ['status', '--porcelain=v2', '--branch']);

        if (null === $output) {
            return null;
        }

        $branch = null;
        $head = null;
        $changes = 0;

        foreach (explode("\n", $output) as $line) {
            if (str_starts_with($line, '# branch.head ')) {
                $branch = substr($line, strlen('# branch.head '));
            } elseif (str_starts_with($line, '# branch.oid ')) {
                $oid = substr($line, strlen('# branch.oid '));
                $head = '(initial)' === $oid ? null : $oid;
            } elseif ('' !== $line && ! str_starts_with($line, '#')) {
                ++$changes;
            }
        }

        if (null === $branch) {
            return null;
        }

        // Detached: named by the commit it stands on, as git names it.
        if ('(detached)' === $branch) {
            $branch = null === $head ? $branch : substr($head, 0, 7);
        }

        return ['branch' => $branch, 'head' => $head, 'changes' => $changes];
    }

    /**
     * A commit's short hash and the first line of its message.
     *
     * @return array{hash: string, subject: string}|null
     */
    public function commit(string $repository, string $revision): ?array
    {
        // The options end before the revision: one opening on a dash would be
        // read as one of them, and `--output` writes into the file it names.
        $output = $this->git($repository, ['log', '-1', '--format=%h%x00%s', '--end-of-options', $revision]);

        if (null === $output || ! str_contains($output, "\0")) {
            return null;
        }

        [$hash, $subject] = explode("\0", $output, 2);

        return ['hash' => $hash, 'subject' => $subject];
    }

    /**
     * The commits reachable from HEAD, newest first and each after its
     * children (`--topo-order`), as a history graph needs them: full hash,
     * parents, subject, author, date (ISO 8601) and the refs pointing at it
     * (`HEAD -> main`, `origin/main`, `tag: v1.0`), split.
     *
     * A page of them: `$limit` from the `$skip`-th on, the order being the
     * same from one call to the next as long as no commit comes in — a history
     * read page after page.
     *
     * Given a `$path` — relative to the repository —, the commits that touched
     * it, each one's parents rewritten to the previous of those
     * (`--parents`): the file's own history, a graph that holds together.
     *
     * @return array<array{hash: string, parents: string[], subject: string, author: string, date: string, refs: string[]}>|null
     */
    public function log(
        string $repository,
        int $limit = 50,
        ?string $path = null,
        int $skip = 0,
    ): ?array {
        $output = $this->git($repository, array_merge([
            'log',
            '--topo-order',
            '--max-count='.max(1, $limit),
            '--skip='.max(0, $skip),
            '--format=%H%x00%P%x00%s%x00%an%x00%aI%x00%D%x1e',
        ], null === $path ? [] : ['--parents', '--', $path]));

        if (null === $output) {
            return null;
        }

        $commits = [];

        foreach (explode("\x1e", $output) as $record) {
            $fields = explode("\0", trim($record, "\n"));

            if (count($fields) < 6) {
                continue;
            }

            [$hash, $parents, $subject, $author, $date, $refs] = $fields;

            $commits[] = [
                'hash' => $hash,
                'parents' => '' === $parents ? [] : explode(' ', $parents),
                'subject' => $subject,
                'author' => $author,
                'date' => $date,
                'refs' => '' === $refs ? [] : array_map('trim', explode(',', $refs)),
            ];
        }

        return $commits;
    }

    /**
     * How many commits `log()` reads through, page after page: those reachable
     * from HEAD, or those touching `$path`. Null when the repository cannot be
     * read, and 0 when it has no commit yet.
     */
    public function count(
        string $repository,
        ?string $path = null,
    ): ?int {
        $status = $this->status($repository);

        if (null === $status) {
            return null;
        }

        // A repository without a commit has no HEAD to count from.
        if (null === $status['head']) {
            return 0;
        }

        $output = $this->git($repository, array_merge(
            ['rev-list', '--count', 'HEAD'],
            null === $path ? [] : ['--', $path]
        ));

        // A count git did not finish — killed at the deadline, or failed — is
        // not known: answered as 0, a history that has commits would be
        // paged as an empty one.
        return null === $output ? null : (int) $output;
    }

    /**
     * Whether git is at work in that repository right now: a commit, a checkout
     * or an add holds the index lock, and reading beside it is reading a state
     * about to change.
     */
    public function isBusy(string $repository): bool
    {
        return is_file($repository.'/.git/index.lock');
    }

    private function git(string $repository, array $arguments): ?string
    {
        if (! is_dir($repository.'/.git') && ! is_file($repository.'/.git')) {
            return null;
        }

        $process = new Process(
            array_merge(
                // A repository owned by someone else is refused otherwise, and
                // the container runs git as whoever runs PHP.
                ['git', '--no-optional-locks', '-c', 'safe.directory='.$repository, '-c', 'core.fsmonitor=false', '-C', $repository],
                $arguments
            ),
            env: [
                'GIT_OPTIONAL_LOCKS' => '0',
                'GIT_TERMINAL_PROMPT' => '0',
                'LC_ALL' => 'C',
            ],
            timeout: self::TIMEOUT,
        );

        try {
            $process->run();
        } catch (ExceptionInterface) {
            // Timed out and killed, or could not be started: nothing is known.
            return null;
        }

        return $process->isSuccessful() ? rtrim($process->getOutput(), "\n") : null;
    }
}
