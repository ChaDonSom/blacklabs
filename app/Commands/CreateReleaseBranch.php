<?php

namespace App\Commands;

use App\Services\FindsIssueBranches;
use App\Services\ManagesGitWorktrees;
use App\Services\MergesBranches;
use App\Services\RunsProcesses;
use CzProject\GitPhp\Git;
use Exception;
use Illuminate\Support\Facades\Log;
use LaravelZero\Framework\Commands\Command;

class CreateReleaseBranch extends Command
{
    use FindsIssueBranches;
    use ManagesGitWorktrees;
    use MergesBranches;
    use RunsProcesses;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'create-release-branch
                            {level : The level of the release (major, minor, patch, prerelease) (required)}
                            {issues : The issues to pull into the release branch (required, comma- or hyphen-separated)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create a release branch from dev, pulling in the listed issues and creating a PR.';

    /**
     * Execute the console command.
     */
    public function handle(Git $git)
    {
        $originalLevel = $this->argument('level');
        $isExplicitVersion = $this->isVersionNumber($originalLevel);

        $level = $originalLevel;
        if ($isExplicitVersion) {
            // If the level is a version number and doesn't have -x in it, we'll add that.
            if (! str_contains($level, '-')) {
                $level = "{$level}-0";
            }
        } else {
            // If the level doesn't have 'pre' in it, we'll add it.
            if (in_array($level, ['major', 'minor', 'patch']) && ! str_contains($level, 'pre')) {
                $level = "pre{$level}";
            }
        }
        $issues = str_replace('-', ',', $this->argument('issues'));

        $this->info('Checking out dev branch.');
        try {
            $this->checkoutBranch('dev');
        } catch (Exception $e) {
            $this->error("Failed to switch to dev: {$e->getMessage()}. Aborting.");

            return 1;
        }
        $repo = $git->open(getcwd());

        $this->info('Pulling latest dev branch.');
        $repo->pull();

        $version = $this->getNextVersionWithoutCommitting($level); // This is because we don't want to commit the
        // version change until we've merged the issue branches in
        Log::debug("Version: {$version}");

        if ($isExplicitVersion) {
            // For explicit versions, fail fast only if this exact version is reserved remotely.
            if ($this->isExactVersionReservedRemotely($version)) {
                $this->error("Version {$version} is already reserved remotely. Please choose a different version.");

                return 1;
            }
        } else {
            // For level-based versions, advance until we find an unreserved version.
            while ($this->isVersionFamilyReservedRemotely($version)) {
                $this->warn("Version {$version} is already reserved remotely. Trying next version...");
                $version = $this->nextVersionForLevel($version, $level);
            }
        }

        $this->info("Creating release branch for version {$version}.");

        $issuesFormattedForBranch = str_replace(',', '-', $issues);
        $branchName = "release/{$version}/{$issuesFormattedForBranch}";
        try {
            $this->runProcess("git checkout -b {$branchName}");
        } catch (Exception $e) {
            if (str_contains($e->getMessage(), 'already exists')) {
                $shouldDeleteIt = $this->confirm("Branch {$branchName} already exists. Should we delete it?", true);
                if ($shouldDeleteIt) {
                    $this->runProcess("git branch -D {$branchName}");
                    $this->runProcess("git checkout -b {$branchName}");
                } else {
                    $this->error("Branch {$branchName} already exists. Please delete it or choose a different version.");

                    return 1;
                }
            } else {
                $this->error("Failed to create branch {$branchName}. Aborting.");

                return 1;
            }
        }

        if ($this->runProcess('git branch --show-current') !== $branchName) {
            $this->error("Failed to switch to {$branchName}. Aborting.");

            return 1;
        }

        $this->info('Pulling issue branches into release branch.');
        $issuesArray = explode(',', $issues);
        Log::debug('Issues array: ' . print_r($issuesArray, true));
        $issueBranches = $this->findIssueBranches($issuesArray);

        $this->mergeBranches($issueBranches);

        // Officially apply the version
        try {
            $this->runProcess("npm version $version"); // This will commit the version change
        } catch (Exception $e) {
            if (str_contains($e->getMessage(), 'already exists')) {
                $this->warn('The git tag already exists. Please set it up manually.');
            } else {
                $this->error('Failed to apply the version for some other reason: ' . $e->getMessage());
                $this->error('Please set it up manually, then push the branch and tags, and create the PR.');

                return 1;
            }
        }

        $this->info('Pushing release branch to origin.');
        $this->runProcess("git push --atomic origin {$branchName} {$version}");

        $this->info('Creating release PR.');
        $prBody = '- #' . implode("\n- #", $issuesArray) . "\n";
        // We don't run this in testing mode, because I don't feel like figuring out how to mock the gh command for now.
        if (! app()->runningUnitTests()) {
            try {
                $this->runProcess(<<<bash
                    gh pr create \
                        --title 'Release {$version}' \
                        --body '$prBody' \
                        --base dev \
                        --head {$branchName} \
                        --assignee @me
                bash);
            } catch (Exception $e) {
                $this->warn('Failed to create PR. Please create it manually.');
            }
        }

        $this->info('Done.');
        $this->info("Branch: {$branchName}");

        return 0;
    }

    /**
     * Check whether a version is already reserved on the remote (tag or release branch exists).
     */
    private function isExactVersionReservedRemotely(string $version): bool
    {
        $exactTag = $this->runProcess("git ls-remote --tags origin 'refs/tags/{$version}'");
        if (! empty($exactTag)) {
            return true;
        }

        $exactBranches = $this->runProcess("git ls-remote --heads origin 'refs/heads/release/{$version}/*'");

        return ! empty($exactBranches);
    }

    /**
     * Check whether a version family is already reserved on the remote.
     */
    private function isVersionFamilyReservedRemotely(string $version): bool
    {
        // Strip prerelease counter (v0.57.0-0 → v0.57.0) to check the exact base version and its prerelease variants.
        $baseVersion = preg_replace('/-\d+$/', '', $version);

        // Check for the exact remote tag for this base version.
        $exactTag = $this->runProcess("git ls-remote --tags origin 'refs/tags/{$baseVersion}'");
        if (! empty($exactTag)) {
            return true;
        }

        // Check for any prerelease tags derived from this base version (e.g. v1.0.1-0, v1.0.1-1).
        $prereleaseTags = $this->runProcess("git ls-remote --tags origin 'refs/tags/{$baseVersion}-*'");
        if (! empty($prereleaseTags)) {
            return true;
        }

        // Check for any remote release branch that uses this exact base version (e.g. release/v1.0.1/... or release/v1.0.1-0/...).
        $exactBranches = $this->runProcess("git ls-remote --heads origin 'refs/heads/release/{$baseVersion}/*'");
        if (! empty($exactBranches)) {
            return true;
        }

        $prereleaseBranches = $this->runProcess("git ls-remote --heads origin 'refs/heads/release/{$baseVersion}-*'");

        return ! empty($prereleaseBranches);
    }

    /**
     * Given a reserved candidate version and the original bump level, return the next candidate to try.
     */
    private function nextVersionForLevel(string $version, string $level): string
    {
        $base = preg_replace('/-\d+$/', '', ltrim($version, 'v'));
        [$major, $minor, $patch] = array_map('intval', explode('.', $base));

        if (str_contains($level, 'major')) {
            return 'v' . ($major + 1) . '.0.0-0';
        } elseif (str_contains($level, 'minor')) {
            return 'v' . $major . '.' . ($minor + 1) . '.0-0';
        } else {
            return 'v' . $major . '.' . $minor . '.' . ($patch + 1) . '-0';
        }
    }

    /**
     * Get the next version number. This will run npm version, then throw out the file changes and tag.
     *
     * @param  string  $versionOrLevel  The level of the release (major, minor, patch, prerelease) - or - the version number
     * @return string The next version number
     *
     * @throws Exception If something goes wrong with the commands
     */
    public function getNextVersionWithoutCommitting(string $versionOrLevel): string
    {
        // Get the next version
        $version = $this->runProcess("npm version $versionOrLevel --no-git-tag-version");

        // Toss out the changes to package.json
        $this->runProcess('git checkout package.json');
        $this->runProcess('git checkout package-lock.json');
        // Also toss out the tag
        if ($this->runProcess("git tag -l {$version}")) {
            $this->runProcess("git tag -d {$version}");
        }

        return $version;
    }

    /**
     * Determine whether the given string is a version number.
     */
    private function isVersionNumber(string $string): bool
    {
        return preg_match('/^v?\d+\.\d+\.\d+(-\d+)?$/', $string);
    }
}
