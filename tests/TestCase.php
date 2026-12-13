<?php

declare(strict_types=1);

namespace Publicala\NightwatchCap\Tests;

use Illuminate\Contracts\Config\Repository;
use Closure;
use Laravel\Nightwatch\NightwatchServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Publicala\NightwatchCap\NightwatchCapServiceProvider;

abstract class TestCase extends Orchestra
{
    /**
     * @var array<string, mixed>|null
     */
    private ?array $nightwatchConfig = null;

    private ?Closure $beforeProvidersBoot = null;

    /**
     * Boot the application again in the order package discovery gives: Nightwatch
     * builds its state from the config, then the package boots.
     *
     * @param  array<string, mixed>  $config
     */
    public function bootWithNightwatch(array $config, ?Closure $beforeProvidersBoot = null): void
    {
        $this->nightwatchConfig = ['enabled' => true, 'token' => 'test-token', ...$config];
        $this->beforeProvidersBoot = $beforeProvidersBoot;

        $this->refreshApplication();
    }

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ...($this->nightwatchConfig === null ? [] : [NightwatchServiceProvider::class]),
            NightwatchCapServiceProvider::class,
        ];
    }

    /**
     * Nightwatch builds its state when it registers, so the config a build step
     * cached has to be in place before any provider registers.
     */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        if ($this->nightwatchConfig === null) {
            return;
        }

        $app->make(Repository::class)->set('nightwatch', $this->nightwatchConfig);
        $app->booting($this->beforeProvidersBoot ?? fn (): null => null);
    }
}
