<?php

declare(strict_types=1);

use App\Support\Deployment\DeploymentCheck;
use App\Support\Deployment\DeploymentIssue;
use Illuminate\Support\Facades\Artisan;

/**
 * A configuration like the one Terraform gives the staging app.
 */
function stagingConfig(): void
{
    config([
        'app.env' => 'staging',
        'app.debug' => false,
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.url' => 'https://studyloop-staging.example.org',
        'session.secure' => true,
        'session.driver' => 'redis',
        'cache.default' => 'redis',
        'queue.default' => 'redis',
        'database.default' => 'mysql',
        'database.connections.mysql.password' => 'a-generated-database-password',
        'database.connections.mysql.options' => [PDO::MYSQL_ATTR_SSL_CA => '/tmp/db-ca.crt'],
        'database.redis.default.url' => 'rediss://default:pw@valkey.internal:25061',
        'database.redis.cache.url' => 'rediss://default:pw@valkey.internal:25061',
        'logging.default' => 'json',
        'studyloop.materials.disk' => 's3',
        'filesystems.disks.s3.driver' => 's3',
        'filesystems.disks.s3.bucket' => 'studyloop-staging-materials',
        'filesystems.disks.s3.key' => 'AKIAEXAMPLE',
        'filesystems.disks.s3.secret' => 'a-generated-secret',
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.app_id' => 'studyloop-staging',
        'broadcasting.connections.reverb.key' => 'a-generated-key',
        'broadcasting.connections.reverb.secret' => 'a-generated-reverb-secret',
        'studyloop.ai.provider' => 'mock',
        'studyloop.demo_password' => 'correct-horse-battery-staple',
    ]);
}

/**
 * @return list<string>
 */
function issueCodes(): array
{
    return array_map(
        fn (DeploymentIssue $issue): string => "{$issue->code} {$issue->key}",
        app(DeploymentCheck::class)->issues(),
    );
}

it('accepts the staging configuration', function (): void {
    stagingConfig();

    expect(issueCodes())->toBe([])
        ->and(Artisan::call('deploy:check'))->toBe(0)
        ->and(Artisan::output())->toContain('passed every check');
});

it('refuses each unsafe setting by code and key', function (array $settings, string $expected): void {
    stagingConfig();
    config($settings);

    expect(issueCodes())->toContain($expected);
})->with([
    'debug pages' => [['app.debug' => true], 'debug_enabled app.debug'],
    'no app key' => [['app.key' => ''], 'missing_app_key app.key'],
    'plain http url' => [['app.url' => 'http://studyloop-staging.example.org'], 'insecure_app_url app.url'],
    'cookie without Secure' => [['session.secure' => null], 'insecure_session_cookie session.secure'],
    'sqlite' => [['database.default' => 'sqlite'], 'unsupported_database database.default'],
    'example db password' => [['database.connections.mysql.password' => 'password'], 'weak_database_password database.connections.mysql.password'],
    'empty db password' => [['database.connections.mysql.password' => ''], 'weak_database_password database.connections.mysql.password'],
    'mysql without CA' => [['database.connections.mysql.options' => []], 'database_tls_missing database.connections.mysql.options'],
    'file sessions' => [['session.driver' => 'file'], 'redis_driver_required session.driver'],
    'sync queue' => [['queue.default' => 'sync'], 'redis_driver_required queue.default'],
    'array cache' => [['cache.default' => 'array'], 'redis_driver_required cache.default'],
    'plain redis url' => [['database.redis.default.url' => 'redis://valkey.internal:25061'], 'redis_tls_missing database.redis.default'],
    'plain cache redis' => [['database.redis.cache.url' => null, 'database.redis.cache.host' => 'valkey.internal'], 'redis_tls_missing database.redis.cache'],
    'text logs' => [['logging.default' => 'stack'], 'log_channel_not_json logging.default'],
    'material on local disk' => [['studyloop.materials.disk' => 'local'], 'material_storage_not_shared studyloop.materials.disk'],
    'bucket missing' => [['filesystems.disks.s3.bucket' => null], 'object_storage_incomplete filesystems.disks.s3.bucket'],
    'local reverb secret' => [['broadcasting.connections.reverb.secret' => 'studyloop-local-secret'], 'default_reverb_credentials broadcasting.connections.reverb.secret'],
    'unknown ai provider' => [['studyloop.ai.provider' => 'openai'], 'unknown_ai_provider studyloop.ai.provider'],
    'unknown scheduler' => [['studyloop.scheduler.algorithm' => 'anki'], 'unknown_scheduler studyloop.scheduler.algorithm'],
    'csp report only' => [['studyloop.security.csp.mode' => 'report-only'], 'csp_not_enforced studyloop.security.csp.mode'],
    'csp off' => [['studyloop.security.csp.mode' => 'off'], 'csp_not_enforced studyloop.security.csp.mode'],
    'wildcard connect source' => [['studyloop.security.csp.connect_src' => '*'], 'invalid_csp_source studyloop.security.csp.connect_src'],
    'directive smuggled into connect source' => [['studyloop.security.csp.connect_src' => "wss://a.example; script-src 'unsafe-inline'"], 'invalid_csp_source studyloop.security.csp.connect_src'],
    'plain http report uri' => [['studyloop.security.csp.report_uri' => 'http://reports.example.org/csp'], 'invalid_csp_report_uri studyloop.security.csp.report_uri'],
    'livewire limit off' => [['studyloop.security.rate_limits.livewire_requests_per_minute' => 0], 'rate_limit_disabled studyloop.security.rate_limits.livewire_requests_per_minute'],
    'short demo password' => [['studyloop.demo_password' => 'demo-pass-123'], 'weak_demo_password studyloop.demo_password'],
]);

it('accepts the public demo with a demo password and the mock model', function (): void {
    stagingConfig();
    config(['studyloop.demo.public' => true, 'studyloop.demo.reset_at' => '04:00']);

    expect(issueCodes())->toBe([]);
});

it('refuses public demo settings by code and key', function (array $settings, string $expected): void {
    stagingConfig();
    config(['studyloop.demo.public' => true, 'studyloop.demo.reset_at' => '04:00']);
    config($settings);

    expect(issueCodes())->toBe([$expected]);
})->with([
    'no demo password' => [['studyloop.demo_password' => null], 'missing_demo_password studyloop.demo_password'],
    'hosted model' => [['studyloop.ai.provider' => 'hosted'], 'demo_model_not_mock studyloop.ai.provider'],
    'local model' => [['studyloop.ai.provider' => 'local'], 'demo_model_not_mock studyloop.ai.provider'],
    'reset time without minutes' => [['studyloop.demo.reset_at' => '4'], 'invalid_demo_reset_time studyloop.demo.reset_at'],
    'reset time out of range' => [['studyloop.demo.reset_at' => '24:00'], 'invalid_demo_reset_time studyloop.demo.reset_at'],
]);

it('accepts encrypted Redis given as a tls host or scheme', function (): void {
    stagingConfig();
    config([
        'database.redis.default.url' => null,
        'database.redis.default.host' => 'tls://valkey.internal',
        'database.redis.cache.url' => null,
        'database.redis.cache.host' => 'valkey.internal',
        'database.redis.cache.scheme' => 'tls',
    ]);

    expect(issueCodes())->toBe([]);
});

it('ignores Reverb credentials when broadcasting is off and allows no demo password', function (): void {
    stagingConfig();
    config([
        'broadcasting.default' => 'null',
        'broadcasting.connections.reverb.secret' => 'studyloop-local-secret',
        'studyloop.demo_password' => null,
    ]);

    expect(issueCodes())->toBe([]);
});

it('fails the deploy in staging without printing any value', function (): void {
    stagingConfig();
    config([
        'database.connections.mysql.password' => 'secret',
        'app.url' => 'http://studyloop-staging.example.org',
    ]);

    expect(Artisan::call('deploy:check'))->toBe(1);

    $output = Artisan::output();

    expect($output)->toContain('weak_database_password (database.connections.mysql.password)')
        ->and($output)->toContain('insecure_app_url (app.url)')
        ->and($output)->not->toContain('http://studyloop-staging.example.org')
        ->and($output)->not->toContain('a-generated');
});

it('only warns outside staging and production unless strict', function (): void {
    config(['app.env' => 'local', 'app.debug' => true]);

    expect(Artisan::call('deploy:check'))->toBe(0)
        ->and(Artisan::output())->toContain('not enforced in the')
        ->and(Artisan::call('deploy:check', ['--strict' => true]))->toBe(1);
});

it('is strict in production', function (): void {
    stagingConfig();
    config(['app.env' => 'production', 'app.debug' => true]);

    expect(app(DeploymentCheck::class)->isStrict())->toBeTrue()
        ->and(Artisan::call('deploy:check'))->toBe(1);
});
