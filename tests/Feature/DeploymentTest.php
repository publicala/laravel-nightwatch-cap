<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Laravel\Nightwatch\Core;
use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Nightwatch\NightwatchServiceProvider;
use Publicala\NightwatchCap\NightwatchCapServiceProvider;
use Publicala\NightwatchCap\Tests\Support\RecordingIngest;

/**
 * @return list<string>
 */
function deploymentVariablesOfNightwatch(): array
{
    $config = (string) file_get_contents(dirname((string) new ReflectionClass(NightwatchServiceProvider::class)->getFileName(), 2).'/config/nightwatch.php');

    preg_match("/'deployment' => (.+),\n/", $config, $line);
    preg_match_all("/env\('([A-Z_]+)'/", $line[1] ?? '', $variables);

    return $variables[1];
}

/**
 * Boot the package as an application does, after Nightwatch built its state
 * from the config, and return a record the process sends.
 *
 * @return array<mixed>
 */
function recordOfBootedProcess(): array
{
    app()->register(NightwatchServiceProvider::class);
    app()->register(NightwatchCapServiceProvider::class, force: true);

    $ingest = new RecordingIngest;
    resolve(Core::class)->ingest = $ingest;
    Nightwatch::report(new RuntimeException('Out of stock.'), handled: true);

    return [...$ingest->buffered, ...$ingest->sentNow][0];
}

beforeEach(function (): void {
    Config::set('nightwatch.enabled', true);
    Config::set('nightwatch.token', 'test-token');
    Config::set('nightwatch.deployment');
});

afterEach(function (): void {
    foreach (deploymentVariablesOfNightwatch() as $variable) {
        unset($_SERVER[$variable]);
    }
});

it('sends the deployment the process environment names when the config holds none', function (): void {
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-a1b2';

    expect(recordOfBootedProcess()['deploy'])->toBe('deploy-a1b2');
});

it("reads the variables of Nightwatch's config, the first one set winning", function (int $firstSet): void {
    $variables = deploymentVariablesOfNightwatch();

    foreach (array_slice($variables, $firstSet) as $variable) {
        $_SERVER[$variable] = "deploy-from-{$variable}";
    }

    expect(recordOfBootedProcess()['deploy'])->toBe("deploy-from-{$variables[$firstSet]}");
})->with(fn (): array => array_keys(deploymentVariablesOfNightwatch()));

it('reads past a variable that is set to nothing', function (): void {
    $_SERVER['NIGHTWATCH_DEPLOY'] = '';
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-a1b2';

    expect(recordOfBootedProcess()['deploy'])->toBe('deploy-a1b2');
});

it('keeps the deployment the config holds', function (): void {
    Config::set('nightwatch.deployment', 'deploy-from-config');
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-from-environment';

    expect(recordOfBootedProcess()['deploy'])->toBe('deploy-from-config');
});

it('sends no deployment when neither the config nor the environment names one', function (): void {
    expect(recordOfBootedProcess()['deploy'])->toBe('');
});

it('leaves a record that goes out before the package boots without a deployment', function (): void {
    $_SERVER['LARAVEL_CLOUD_DEPLOY_UUID'] = 'deploy-a1b2';

    app()->register(NightwatchServiceProvider::class);
    $ingest = new RecordingIngest;
    resolve(Core::class)->ingest = $ingest;
    Nightwatch::report(new RuntimeException('Out of stock.'), handled: true);

    expect($ingest->buffered[0]['deploy'])->toBe('');
});

it('cuts the deployment to the 255 bytes Nightwatch stores', function (): void {
    $_SERVER['NIGHTWATCH_DEPLOY'] = str_repeat('a', 300);

    expect(recordOfBootedProcess()['deploy'])->toBe(str_repeat('a', 255));
});

it('sends the name of the host that runs the process when the config holds no server', function (): void {
    Config::set('nightwatch.server');

    expect(recordOfBootedProcess()['server'])->toBe(gethostname());
});
