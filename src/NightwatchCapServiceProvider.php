<?php

declare(strict_types=1);

namespace Publicala\NightwatchCap;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;
use Laravel\Nightwatch\Console\Sample;
use Laravel\Nightwatch\Core;
use Laravel\Nightwatch\Events\IngestingEvents;
use Laravel\Nightwatch\Types\Str;
use Publicala\NightwatchCap\Console\ReportCapAlerts;

final class NightwatchCapServiceProvider extends ServiceProvider
{
    /**
     * Prime minutes past the hour, clear of :00 and every five-minute mark, where
     * other scheduled tasks cluster.
     */
    private const array ALERT_MINUTES = [7, 11, 13, 17, 19, 23, 29, 31, 37, 41, 43, 47, 53, 59];

    /**
     * The variables Nightwatch's config reads the deployment from, in its order.
     */
    private const array DEPLOYMENT_VARIABLES = ['NIGHTWATCH_DEPLOY', 'LARAVEL_CLOUD_DEPLOY_UUID', 'FORGE_DEPLOY_COMMIT', 'VAPOR_COMMIT_HASH'];

    public function boot(): void
    {
        $this->app->make(Dispatcher::class)->listen(IngestingEvents::class, MonthlyEventCap::class);

        $this->readDeploymentFromProcessEnvironment();

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([ReportCapAlerts::class]);

        // Nightwatch leaves Core unbound when its own provider fails to register, and
        // Sample::never() resolves Core as soon as the entry is built.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (! $this->app->bound(Core::class)) {
                return;
            }

            $schedule->command(ReportCapAlerts::class)->hourlyAt($this->alertMinute())->tap(Sample::never());
        });
    }

    /**
     * A config cached in a build step, before the platform names the deploy,
     * holds no deployment. The process that runs the application has the
     * variable, so its records carry what the config would read there.
     */
    private function readDeploymentFromProcessEnvironment(): void
    {
        if (! $this->app->bound(Core::class)) {
            return;
        }

        $state = $this->app->make(Core::class)->executionState;

        if ($state->deploy !== '') {
            return;
        }

        $deployment = Arr::first(
            Arr::map(self::DEPLOYMENT_VARIABLES, fn (string $variable): mixed => Env::get($variable)),
            fn (mixed $value): bool => is_string($value) && $value !== '',
        );

        $state->deploy = Str::tinyText(is_string($deployment) ? $deployment : '');
    }

    /**
     * The application's name picks its minute, so the applications that share a
     * host or a Nightwatch organization do not all run the command at once. The
     * mask keeps the hash's low 28 bits, which are the same on 32- and 64-bit PHP.
     *
     * @return int<7, 59>
     */
    private function alertMinute(): int
    {
        $application = $this->app->make(Repository::class)->get('app.name');

        return self::ALERT_MINUTES[(crc32(is_string($application) ? $application : 'Laravel') & 0x0FFFFFFF) % count(self::ALERT_MINUTES)];
    }
}
