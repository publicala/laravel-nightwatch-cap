<?php

declare(strict_types=1);

namespace Publicala\NightwatchCap;

use Illuminate\Support\Env;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Laravel\Nightwatch\Core;
use Laravel\Nightwatch\State\CommandState;
use Laravel\Nightwatch\State\RequestState;
use Laravel\Nightwatch\Types\Str;
use Throwable;

/**
 * The deployment the running process names. A config cached in a build step,
 * before the platform names the deploy, holds none, and Nightwatch builds
 * its state from that config before a provider can act.
 */
final class ProcessDeployment
{
    /**
     * The variables Nightwatch's config reads the deployment from, in its order.
     */
    public const array VARIABLES = ['NIGHTWATCH_DEPLOY', 'LARAVEL_CLOUD_DEPLOY_UUID', 'FORGE_DEPLOY_COMMIT', 'VAPOR_COMMIT_HASH'];

    /**
     * Nightwatch marks its state internal, so a release can move it. A lookup
     * that fails is logged, and the application boots with no deployment.
     *
     * @param  Core<RequestState|CommandState>  $nightwatch
     */
    public function giveTo(Core $nightwatch): void
    {
        try {
            if ($nightwatch->executionState->deploy === '') {
                $nightwatch->executionState->deploy = Str::tinyText($this->named());
            }
        } catch (Throwable $throwable) {
            $this->warn('nightwatch.deployment_unset', ['reason' => 'lookup_failed', 'exception' => $throwable->getMessage()]);
        }
    }

    private function named(): string
    {
        $configured = Config::get('nightwatch.deployment');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        foreach (self::VARIABLES as $variable) {
            $deployment = Env::get($variable);

            if (is_string($deployment) && $deployment !== '') {
                return $deployment;
            }
        }

        return '';
    }

    /**
     * A logger that throws would stop the boot the warning reports on, so the
     * warning is best effort.
     *
     * @param  array<string, mixed>  $context
     */
    private function warn(string $message, array $context): void
    {
        try {
            Log::warning($message, $context);
        } catch (Throwable) {
            //
        }
    }
}
