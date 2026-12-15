<?php

use CzProject\GitPhp\Git;
use Illuminate\Support\Str;

it('exits without a level or issues', function () {
    try {
        $this->artisan('create-release-branch');
    } catch (Exception $e) {
        expect($e->getMessage())->toContain('Not enough arguments (missing: "level, issues")');
    }
});

it('exits with a level but no issues', function () {
    try {
        $this->artisan('create-release-branch minor');
    } catch (Exception $e) {
        expect($e->getMessage())->toContain('Not enough arguments (missing: "issues")');
    }
});

it('works in a dummy git repo', function (string $issues) {
    $this->artisan("create-release-branch premajor {$issues}")
        ->expectsOutput('Checking out dev branch.')
        ->expectsOutput('Pulling latest dev branch.')
        ->expectsOutput('Creating release branch for version v2.0.0-0.')
        ->expectsOutput('Pulling issue branches into release branch.')
        ->expectsOutput('Finding branch for issue 123...')
        ->expectsOutput('Finding branch for issue 456...')
        ->expectsOutput('Pushing release branch to origin.')
        ->expectsOutput('Creating release PR.')
        ->expectsOutput('Done.')
        ->expectsOutput('Branch: release/v2.0.0-0/123-456')
        ->assertExitCode(0)
        ->run();
})->with(['123,456', '123-456'])->group('dummy-git-repo');

// TODO: Can't seem to test the Laravel Prompt confirm function
// it('asks to continue when hitting merge conflicts', function () {
//     $originRepo = $this->git->open('/tmp/test-repo-origin');
//     $originRepo->checkout($this->branchOneName);
//     chdir('/tmp/test-repo-origin');
//     file_put_contents('./test-file-conflict.md', '123');
//     $originRepo->addAllChanges();
//     $originRepo->commit('123 commit');
//     $originRepo->checkout($this->branchTwoName);
//     file_put_contents('./test-file-conflict.md', '456');
//     $originRepo->addAllChanges();
//     $originRepo->commit('456 commit');
//     $originRepo->checkout('dev');
//     chdir('/tmp/test-repo');

//     $limitedBranchName = Str::limit($this->branchTwoName, 20, '...');
//     $this->artisan('create-release-branch 0.23.2 123,456')
//         ->expectsOutput('Creating release branch for version 0.23.2.')
//         ->expectsOutput('Checking out dev branch.')
//         ->expectsOutput('Pulling latest dev branch.')
//         ->expectsOutput('Creating release branch.')
//         ->expectsOutput('Pulling issue branches into release branch.')
//         ->expectsOutput('Finding branch for issue 123...')
//         ->expectsOutput('Finding branch for issue 456...')
//         ->expectsOutput('Merge conflict detected with branch ' . $limitedBranchName . '. Please resolve manually, then continue when you\'ve committed the merge.')
//         ->expectsConfirmation('Ready to continue?', 'no')
//         ->run();
// })->group('dummy-git-repo');

it('can delete the branch if instructed to', function () {
    $this->repo->createBranch('release/v2.0.0-0/123-456');

    $this->artisan('create-release-branch major 123,456')
        ->expectsOutput('Checking out dev branch.')
        ->expectsOutput('Pulling latest dev branch.')
        ->expectsOutput('Creating release branch for version v2.0.0-0.')
        ->expectsQuestion('Branch release/v2.0.0-0/123-456 already exists. Should we delete it?', 'yes')
        ->expectsOutput('Pulling issue branches into release branch.')
        ->expectsOutput('Finding branch for issue 123...')
        ->expectsOutput('Finding branch for issue 456...')
        ->expectsOutput('Pushing release branch to origin.')
        ->expectsOutput('Creating release PR.')
        ->expectsOutput('Done.')
        ->expectsOutput('Branch: release/v2.0.0-0/123-456')
        ->assertExitCode(0)
        ->run();
})->group('dummy-git-repo');

it('can skip missing issue branches', function () {
    $this->artisan('create-release-branch major 123,324')
        ->expectsOutput('Checking out dev branch.')
        ->expectsOutput('Pulling latest dev branch.')
        ->expectsOutput('Creating release branch for version v2.0.0-0.')
        ->expectsOutput('Pulling issue branches into release branch.')
        ->expectsOutput('Finding branch for issue 123...')
        ->expectsOutput('No branch found for issue 324. Please choose one, or skip this issue for now.')
        ->expectsQuestion('Choose a branch for issue 324', 'Skip')
        ->run();
})->group('dummy-git-repo');

it('can use provided missing issue branches', function () {
    $this->branchThreeName = 'different-name-' . Str::kebab(collect(fake()->words())->join('-'));
    $this->repo->createBranch($this->branchThreeName, true);
    touch('./README-324.md');
    $this->repo->addAllChanges();
    $this->repo->commit('324 commit');
    exec('git push --set-upstream origin ' . $this->branchThreeName);

    $this->artisan('create-release-branch patch 123,324')
        ->expectsOutput('Checking out dev branch.')
        ->expectsOutput('Pulling latest dev branch.')
        ->expectsOutput('Creating release branch for version v1.0.1-0.')
        ->expectsOutput('Pulling issue branches into release branch.')
        ->expectsOutput('Finding branch for issue 123...')
        ->expectsOutput('Finding branch for issue 324...')
        ->expectsOutput('No branch found for issue 324. Please choose one, or skip this issue for now.')
        ->expectsQuestion('Choose a branch for issue 324', $this->branchThreeName)
        ->expectsOutput('Pushing release branch to origin.')
        ->expectsOutput('Creating release PR.')
        ->expectsOutput('Done.')
        ->expectsOutput('Branch: release/v1.0.1-0/123-324')
        ->assertExitCode(0)
        ->run();
})->group('dummy-git-repo');

it('doesnt add vs from the tag', function () {
    $this->artisan('create-release-branch minor 123,456')
        ->expectsOutput('Checking out dev branch.')
        ->expectsOutput('Pulling latest dev branch.')
        ->expectsOutput('Creating release branch for version v1.1.0-0.')
        ->expectsOutput('Pulling issue branches into release branch.')
        ->expectsOutput('Finding branch for issue 123...')
        ->expectsOutput('Finding branch for issue 456...')
        ->expectsOutput('Pushing release branch to origin.')
        ->expectsOutput('Creating release PR.')
        ->expectsOutput('Done.')
        ->expectsOutput('Branch: release/v1.1.0-0/123-456')
        ->assertExitCode(0)
        ->run();
    // Then also check the tag it created and make sure the tag has only one 'v'
    $tags = $this->runProcess('git tag --list v1.1.0*');
    $tags = explode("\n", $tags);
    $tags = array_filter($tags);
    expect(end($tags))->toBe('v1.1.0-0');
})->group('dummy-git-repo');

it('aborts when the release branch cannot be created', function () {
    $this->artisan('create-release-branch major 123,45:6')
        ->expectsOutput('Checking out dev branch.')
        ->expectsOutput('Pulling latest dev branch.')
        ->expectsOutput('Creating release branch for version v2.0.0-0.')
        ->expectsOutput('Failed to create branch release/v2.0.0-0/123-45:6. Aborting.')
        ->assertExitCode(1)
        ->run();
})->group('dummy-git-repo');

it('advances to the next version when the computed version is already reserved on the remote', function () {
    // Create a tag v2.0.0-0 directly in the origin to simulate a parallel release that reserved it.
    exec('git -C /tmp/test-repo-origin tag v2.0.0-0');

    $this->artisan('create-release-branch major 123,456')
        ->expectsOutput('Checking out dev branch.')
        ->expectsOutput('Pulling latest dev branch.')
        ->expectsOutput('Version v2.0.0-0 is already reserved remotely. Trying next version...')
        ->expectsOutput('Creating release branch for version v3.0.0-0.')
        ->expectsOutput('Pulling issue branches into release branch.')
        ->expectsOutput('Pushing release branch to origin.')
        ->expectsOutput('Creating release PR.')
        ->expectsOutput('Done.')
        ->expectsOutput('Branch: release/v3.0.0-0/123-456')
        ->assertExitCode(0)
        ->run();
})->group('dummy-git-repo');

it('advances to the next version when a remote release branch reserves the version', function () {
    // Create a release branch in the origin to simulate a parallel release that reserved v2.0.0-0.
    $this->originRepo->createBranch('release/v2.0.0-0/999');

    $this->artisan('create-release-branch major 123,456')
        ->expectsOutput('Checking out dev branch.')
        ->expectsOutput('Pulling latest dev branch.')
        ->expectsOutput('Version v2.0.0-0 is already reserved remotely. Trying next version...')
        ->expectsOutput('Creating release branch for version v3.0.0-0.')
        ->expectsOutput('Pulling issue branches into release branch.')
        ->expectsOutput('Pushing release branch to origin.')
        ->expectsOutput('Creating release PR.')
        ->expectsOutput('Done.')
        ->expectsOutput('Branch: release/v3.0.0-0/123-456')
        ->assertExitCode(0)
        ->run();
})->group('dummy-git-repo');

it('fails fast when an explicit version is already reserved on the remote', function () {
    // Create a tag v1.5.0-0 directly in the origin to simulate a reserved version.
    exec('git -C /tmp/test-repo-origin tag v1.5.0-0');

    $this->artisan('create-release-branch v1.5.0 123,456')
        ->expectsOutput('Checking out dev branch.')
        ->expectsOutput('Pulling latest dev branch.')
        ->expectsOutput('Version v1.5.0-0 is already reserved remotely. Please choose a different version.')
        ->assertExitCode(1)
        ->run();
})->group('dummy-git-repo');

it('allows an explicit prerelease version when only a sibling prerelease is reserved remotely', function () {
    // Reserve v1.5.0-0 remotely, but request v1.5.0-1 explicitly.
    exec('git -C /tmp/test-repo-origin tag v1.5.0-0');

    $this->artisan('create-release-branch v1.5.0-1 123,456')
        ->expectsOutput('Checking out dev branch.')
        ->expectsOutput('Pulling latest dev branch.')
        ->expectsOutput('Creating release branch for version v1.5.0-1.')
        ->expectsOutput('Pulling issue branches into release branch.')
        ->expectsOutput('Pushing release branch to origin.')
        ->expectsOutput('Creating release PR.')
        ->expectsOutput('Done.')
        ->expectsOutput('Branch: release/v1.5.0-1/123-456')
        ->assertExitCode(0)
        ->run();
})->group('dummy-git-repo');
