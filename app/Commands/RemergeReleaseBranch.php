<?php

namespace App\Commands;

use App\Services\FindsIssueBranches;
use App\Services\ManagesGitWorktrees;
use App\Services\MergesBranches;
use App\Services\RunsProcesses;
use App\Services\UsesGitHubCLI;
use LaravelZero\Framework\Commands\Command;

use function Laravel\Prompts\search;

class RemergeReleaseBranch extends Command
{
    use FindsIssueBranches;
    use ManagesGitWorktrees;
    use MergesBranches;
    use RunsProcesses;
    use UsesGitHubCLI;

    protected $signature = 'remerge-release-branch
                            {issues? : The issue branches to merge into the release branch (comma-separated)}
                            {release-branch? : The release branch to merge new changes into}
                            ';

    protected $description = 'Merge issues into a release branch, bump tag, push; Forge then auto-deploys';

    public function handle()
    {
        $releaseBranch = $this->argument('release-branch');
        $issues = $this->argument('issues');

        if (! $issues) {
            // Try get the issue from the current branch
            $this->info('No issues given, trying to get the issue from the current branch...');
            $currentBranch = $this->runProcess('git rev-parse --abbrev-ref HEAD');
            if ($this->isIssueBranch($currentBranch)) {
                $issues = $this->getIssueNumberFromIssueBranch($currentBranch);
            } else {
                // Try to find the issue using GitHub CLI
                $this->info("Branch doesn't follow issue naming pattern. Checking GitHub for linked issue...");
                $issueNumber = $this->getIssueForBranch($currentBranch);
                if ($issueNumber) {
                    $this->info("Found issue #{$issueNumber} linked to branch {$currentBranch} on GitHub.");
                    $issues = $issueNumber;
                }
            }
        }

        if (! $issues) {
            $this->error('No issues given and no issue branch checked out.');

            return;
        }

        if (! $releaseBranch) {
            // Get the release branches that include the given issues in their names
            $this->info('No release branch given, trying to find the release branch from the issues...');
            $releaseBranches = $this->findReleaseBranches(explode(',', $issues));
            $this->info('Found release branches: ' . implode(', ', $releaseBranches));
            if (count($releaseBranches) === 0) {
                $this->error('No release branches found for the given issues.');

                return;
            } elseif (count($releaseBranches) === 1) {
                $releaseBranch = $releaseBranches[0];
            } elseif (count($releaseBranches) > 1) {
                $releaseBranch = search(
                    label: $message ?? 'What branch would you like to merge into?',
                    options: fn(string $value) => strlen($value) > 0
                        ? collect($releaseBranches)->filter(fn($branch) => str_contains($branch, $value))->values()->toArray()
                        : collect($releaseBranches)->toArray(),
                    scroll: 10,
                );
            }

            // Trim 'origin/' from the branch name if it's there
            $releaseBranch = str_replace('origin/', '', $releaseBranch);
        }

        // Trim whitespace from the branch name
        $releaseBranch = trim($releaseBranch);

        // Validate the release branch name to avoid shell command injection
        // Allow only typical safe characters for branch names: letters, numbers, dots, slashes, underscores, and hyphens
        if (! preg_match('/^[A-Za-z0-9._\/-]+$/', $releaseBranch)) {
            $this->error("Invalid release branch name: {$releaseBranch}");
            $this->error('Release branch names can only contain letters, numbers, dots, slashes, underscores, and hyphens.');

            return;
        }

        // Find the issue branches from the issue numbers
        $issueBranches = $this->findIssueBranches(explode(',', $issues));

        // Check out the release branch
        $this->info("Checking out the release branch {$releaseBranch}...");
        $wasAlreadyOnReleaseBranch = $this->isOnBranch($releaseBranch);
        $switchedToWorktree = false;
        if (! $wasAlreadyOnReleaseBranch) {
            $switchedToWorktree = $this->checkoutBranch($releaseBranch);
        }

        // Make sure we're up to date with the remote release branch
        $this->info('Pulling the latest changes from the release branch...');
        $this->runProcess('git pull origin ' . escapeshellarg($releaseBranch));

        // Merge the issue branches into the release branch
        $this->info("Merging the issue branches into the release branch {$releaseBranch}...");
        $this->mergeBranches($issueBranches);

        // Increment the tag's deploy number (prerelease number)
        // Increment the tag using npm version prerelease, then get the new tag
        $tag = '';
        try {
            $this->runProcess('npm version prerelease');
        } catch (\Exception $e) {
            if (str_contains($e->getMessage(), 'already exists')) {
                $this->warn('The git tag already exists. Please set it up manually.');
            } else {
                $this->error('Failed to apply the version for some other reason: ' . $e->getMessage());
                $this->error('Please set it up manually, then push the branch and tags.');
                if (! $wasAlreadyOnReleaseBranch && ! $switchedToWorktree) {
                    $this->runProcess('git checkout -');
                }

                return;
            }
        }
        $tag = trim($this->runProcess('git describe --tags --abbrev=0'));

        // Push the branch and the tags
        $this->info('Pushing the branch and the tag...');
        $this->runProcess('git push origin ' . escapeshellarg($releaseBranch) . ' --follow-tags');

        // Check back out to the original branch (only if we did a normal checkout, not a worktree switch)
        if (! $wasAlreadyOnReleaseBranch && ! $switchedToWorktree) {
            $this->runProcess('git checkout -');
        }

        $this->info('Done!');
        $this->info('Tag: ' . trim($tag));
    }

    /**
     * Determine whether the given branch is an issue branch. Issue branches are named {issue number}-{issue title slug}.
     */
    private function isIssueBranch(string $branchName): bool
    {
        return preg_match('/^\d+-/', $branchName);
    }

    /**
     * Get the issue number from the given issue branch name.
     */
    private function getIssueNumberFromIssueBranch(string $branchName): string
    {
        return explode('-', $branchName)[0];
    }

    /**
     * Get the release branches that include the given issues in their names. Release branches are formatted like
     * release/{version}/{issue numbers, kebab-case}.
     */
    private function findReleaseBranches(array $issues): array
    {
        $releaseBranches = [];
        foreach ($issues as $issue) {
            // Find all release branches that have this issue's number anywhere in their name
            $thisIssuesBranches = $this->runProcess(
                "git branch --list --remote 'origin/release/*/*{$issue}*'"
            );
            $releaseBranches = array_merge($releaseBranches, array_filter(
                explode("\n", $thisIssuesBranches),
                fn($branch) => strlen($branch) > 0
            ));
        }

        return $releaseBranches;
    }

    /**
     * Find if we're already on the given branch.
     */
    private function isOnBranch(string $branchName): bool
    {
        return trim($this->runProcess('git rev-parse --abbrev-ref HEAD')) === $branchName;
    }
}
