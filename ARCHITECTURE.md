# Architecture

- `bootstrap/app.php` creates the Laravel Zero application. Commands in `app/Commands` own CLI workflows and prompts.
- Commands use traits in `app/Services` for shared capabilities. Forge commands use `UsesForgeHttp` for authenticated HTTP and `GetsConsoleSites` for site discovery and short-lived caching.
- The help screen is rendered by `app/Services/GroupedHelpDescriber.php`, bound in `AppServiceProvider`. Groups and hidden commands live in `config/laravel-console-summary.php`; commands without a group appear under `OTHER`.
- Forge state changes flow from a command to the organization-scoped Forge API. Feature tests live in `tests/Feature` and use Laravel's HTTP fakes for API behavior.
- `builds/blacklabs` is a packaged binary generated from the Laravel Zero application; `vendor/` contains dependencies and is not application source.
