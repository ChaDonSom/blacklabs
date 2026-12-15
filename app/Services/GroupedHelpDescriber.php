<?php

namespace App\Services;

use Illuminate\Console\Application;
use NunoMaduro\LaravelConsoleSummary\Contracts\DescriberContract;
use NunoMaduro\LaravelConsoleSummary\Describer;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Renders the help screen with commands grouped by task instead of by name.
 */
class GroupedHelpDescriber extends Describer
{
    protected function describeCommands(Application $application, OutputInterface $output): DescriberContract
    {
        $commands = collect($application->all())
            ->reject(fn ($command) => $command->isHidden())
            ->keyBy(fn ($command) => $command->getName())
            ->except(config('laravel-console-summary.hide'))
            ->sortKeys();

        $groups = collect(config('laravel-console-summary.groups'));
        $width = $commands->keys()->max(fn ($name) => strlen($name)) + 2;

        $groups->put('OTHER', $commands->keys()->diff($groups->flatten())->all())
            ->map(fn ($names) => array_filter($names, fn ($name) => $commands->has($name)))
            ->filter()
            ->each(function ($names, $title) use ($commands, $output, $width) {
                $output->writeln("\n  <fg=yellow;options=bold>{$title}</>");

                foreach ($names as $name) {
                    $output->writeln('  <fg=green>'.str_pad($name, $width).'</>'.$commands[$name]->getDescription());
                }
            });

        $output->writeln("\n  Run <fg=green>blacklabs <command> --help</> for arguments and options.\n");

        return $this;
    }
}
