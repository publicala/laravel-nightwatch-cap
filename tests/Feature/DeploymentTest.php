<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use Laravel\Nightwatch\Core;
use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Nightwatch\NightwatchServiceProvider;
use Publicala\NightwatchCap\ProcessDeployment;
use Publicala\NightwatchCap\Tests\Support\RecordingIngest;

/**
 * @return list<string>
 */
function deploymentVariablesOfNightwatch(): array
{
    $config = (string) file_get_contents(dirname((string) new ReflectionClass(NightwatchServiceProvider::class)->getFileName(), 2).'/config/nightwatch.php');

    preg_match("/'deployment' => (.+),\n/", $config, $line);
    preg_match_all("/env\('([^']+)'/", $line[1] ?? '', $variables);

    return $variables[1];
}

function forgetDeploymentVariables(): void
{
    foreach (ProcessDeployment::VARIABLES as $variable) {
        unset($_SERVER[$variable], $_ENV[$variable]);
        putenv($variable);
    }
}

function reportThroughNightwatch(RecordingIngest $ingest): void
{
    resolve(Core::class)->ingest = $ingest;
    Nightwatch::report(new RuntimeException('Out of stock.'), handled: true);
}

/**
 * A record of an application that booted with the config a build step cached:
 * no deployment, unless the test gives one.
 *
 * @param  array<string, mixed>  $nightwatch
 * @return array<mixed>
 */
function recordOfBootedApplication(array $nightwatch = []): array
{
    test()->bootWithNightwatch(['deployment' => null, ...$nightwatch]);

    $ingest = new RecordingIngest;
    reportThroughNightwatch($ingest);

    return $ingest->buffered[0];
}

beforeEach(fn () => forgetDeploymentVariables());

afterEach(fn () => forgetDeploymentVariables());

it("lists the variables Nightwatch's config reads the deployment from, in its order", function (): void {
    expect(deploymentVariablesOfNightwatch())->toBe(ProcessDeployment::VARIABLES);
});

it('sends the deployment the process environment names when the config holds none', function (): void {
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-a1b2';

    expect(recordOfBootedApplication()['deploy'])->toBe('deploy-a1b2');
});

it('sends the first variable that is set', function (int $firstSet): void {
    foreach (array_slice(ProcessDeployment::VARIABLES, $firstSet) as $variable) {
        $_SERVER[$variable] = "deploy-from-{$variable}";
    }

    expect(recordOfBootedApplication()['deploy'])->toBe('deploy-from-'.ProcessDeployment::VARIABLES[$firstSet]);
})->with(array_keys(ProcessDeployment::VARIABLES));

it('reads past a variable that holds no name', function (string $value): void {
    $_SERVER['NIGHTWATCH_DEPLOY'] = $value;
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-a1b2';

    expect(recordOfBootedApplication()['deploy'])->toBe('deploy-a1b2');
})->with(['', 'true', 'false', 'null', '(empty)']);

it('keeps the deployment Nightwatch read from the config', function (): void {
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-from-environment';

    expect(recordOfBootedApplication(['deployment' => 'deploy-from-config'])['deploy'])->toBe('deploy-from-config');
});

it('keeps the deployment Nightwatch read from the config when the config holds none afterwards', function (): void {
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-from-environment';
    $ingest = new RecordingIngest;

    $this->bootWithNightwatch(['deployment' => 'deploy-from-config'], fn () => config()->set('nightwatch.deployment'));
    reportThroughNightwatch($ingest);

    expect($ingest->buffered[0]['deploy'])->toBe('deploy-from-config');
});

it('sends the deployment a provider puts in the config after Nightwatch registered', function (): void {
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-from-environment';
    $ingest = new RecordingIngest;

    $this->bootWithNightwatch(['deployment' => null], fn () => config()->set('nightwatch.deployment', 'deploy-from-config'));
    reportThroughNightwatch($ingest);

    expect($ingest->buffered[0]['deploy'])->toBe('deploy-from-config');
});

it('sends no deployment when neither the config nor the environment names one', function (): void {
    expect(recordOfBootedApplication()['deploy'])->toBe('');
});

it('cuts the deployment to the 255 bytes Nightwatch stores', function (): void {
    $_SERVER['NIGHTWATCH_DEPLOY'] = str_repeat('a', 300);

    expect(recordOfBootedApplication()['deploy'])->toBe(str_repeat('a', 255));
});

it('leaves a record that another provider creates before the package boots without a deployment', function (): void {
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-a1b2';
    $ingest = new RecordingIngest;

    $this->bootWithNightwatch(['deployment' => null], fn () => reportThroughNightwatch($ingest));
    reportThroughNightwatch($ingest);

    expect(array_column($ingest->buffered, 'deploy'))->toBe(['', 'deploy-a1b2']);
});

it("boots the application and logs a warning when Nightwatch's state is not where the package reads it", function (): void {
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-a1b2';

    $this->bootWithNightwatch(['enabled' => false, 'deployment' => null], function (): void {
        unset(resolve(Core::class)->executionState);

        Log::shouldReceive('warning')
            ->once()
            ->with('nightwatch.deployment_unset', Mockery::on(fn (array $context): bool => $context['reason'] === 'lookup_failed' && str_contains((string) $context['exception'], 'executionState')));
    });

    expect(app()->isBooted())->toBeTrue();
});

it('boots the application even when the logger fails', function (): void {
    $this->bootWithNightwatch(['enabled' => false, 'deployment' => null], function (): void {
        unset(resolve(Core::class)->executionState);

        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('Disk full'));
    });

    expect(app()->isBooted())->toBeTrue();
});

it('logs a warning when the container cannot give Nightwatch', function (): void {
    $container = new Container;
    $container->bind(Core::class, fn (): never => throw new RuntimeException('Nightwatch is not available.'));

    Log::shouldReceive('warning')
        ->once()
        ->with('nightwatch.deployment_unset', ['reason' => 'lookup_failed', 'exception' => 'Nightwatch is not available.']);

    new ProcessDeployment($container)->giveToNightwatch();
});

it('does nothing when Nightwatch is not bound', function (): void {
    Log::shouldReceive('warning')->never();

    new ProcessDeployment(new Container)->giveToNightwatch();
});

it('sends the name of the host that runs the process when the config holds no server', function (): void {
    expect(recordOfBootedApplication(['server' => null])['server'])->toBe(gethostname());
});
