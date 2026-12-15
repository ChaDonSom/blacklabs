<?php

use Illuminate\Support\Facades\Artisan;

it('groups commands by task and puts unlisted commands under OTHER', function () {
    config(['laravel-console-summary.groups' => ['SITES' => ['show-site-branches', 'not-registered']]]);

    Artisan::call('list');
    $help = Artisan::output();

    expect($help)
        ->toMatch('/SITES\n  show-site-branches .*\n\n  OTHER\n/')
        ->toMatch('/OTHER\n(  .*\n)*  checkout /')
        ->not->toContain('not-registered')
        ->not->toContain('  tinker ');
});

it('gives every command in a group a description', function () {
    $commands = Artisan::all();

    foreach (collect(config('laravel-console-summary.groups'))->flatten()->diff(['self-update']) as $name) {
        expect($commands)->toHaveKey($name);
        expect($commands[$name]->getDescription())->not->toBeEmpty();
    }
});
