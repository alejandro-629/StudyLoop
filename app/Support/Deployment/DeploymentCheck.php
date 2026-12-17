<?php

declare(strict_types=1);

namespace App\Support\Deployment;

use App\Support\Reviews\SchedulerRegistry;
use App\Support\Security\ContentSecurityPolicy;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use PDO;

/**
 * Refuses configurations that are fine on a laptop but unsafe on a shared
 * server: debug pages, plain-HTTP URLs and cookies, unencrypted database or
 * Redis connections, material on the container's own disk, the local Reverb
 * credentials, short demo passwords. Runs before migrations on every
 * staging/production deploy (`php artisan deploy:check`).
 *
 * Issues name a code and the config key only, never the value, so the output
 * is safe to keep in deploy logs.
 */
final class DeploymentCheck
{
    /** Environments where an issue fails the deploy. */
    public const array STRICT_ENVIRONMENTS = ['staging', 'production'];

    public const int MIN_DEMO_PASSWORD_LENGTH = 16;

    /** Values from `.env.example` that must never reach a shared server. */
    private const array LOCAL_PLACEHOLDERS = [
        'password',
        'secret',
        'studyloop-local',
        'studyloop-local-key',
        'studyloop-local-secret',
    ];

    public function __construct(private readonly Repository $config) {}

    public function isStrict(): bool
    {
        return in_array($this->config->get('app.env'), self::STRICT_ENVIRONMENTS, true);
    }

    /**
     * @return list<DeploymentIssue>
     */
    public function issues(): array
    {
        $issues = [];

        if ($this->config->get('app.debug') === true) {
            $issues[] = new DeploymentIssue('debug_enabled', 'app.debug');
        }

        if (! $this->filled('app.key')) {
            $issues[] = new DeploymentIssue('missing_app_key', 'app.key');
        }

        if (! str_starts_with($this->string('app.url'), 'https://')) {
            $issues[] = new DeploymentIssue('insecure_app_url', 'app.url');
        }

        if ($this->config->get('session.secure') !== true) {
            $issues[] = new DeploymentIssue('insecure_session_cookie', 'session.secure');
        }

        array_push($issues, ...$this->databaseIssues(), ...$this->redisIssues());

        if ($this->config->get('logging.default') !== 'json') {
            $issues[] = new DeploymentIssue('log_channel_not_json', 'logging.default');
        }

        array_push($issues, ...$this->storageIssues(), ...$this->broadcastIssues());

        if (! in_array($this->config->get('studyloop.ai.provider'), ['mock', 'hosted', 'local'], true)) {
            $issues[] = new DeploymentIssue('unknown_ai_provider', 'studyloop.ai.provider');
        }

        if (! in_array($this->config->get('studyloop.scheduler.algorithm'), SchedulerRegistry::ALGORITHMS, true)) {
            $issues[] = new DeploymentIssue('unknown_scheduler', 'studyloop.scheduler.algorithm');
        }

        array_push($issues, ...$this->securityIssues());

        $demoPassword = $this->string('studyloop.demo_password');

        if ($demoPassword !== '' && mb_strlen($demoPassword) < self::MIN_DEMO_PASSWORD_LENGTH) {
            $issues[] = new DeploymentIssue('weak_demo_password', 'studyloop.demo_password');
        }

        array_push($issues, ...$this->publicDemoIssues($demoPassword));

        return $issues;
    }

    /**
     * @return list<DeploymentIssue>
     */
    private function databaseIssues(): array
    {
        $default = $this->string('database.default');

        if ($default !== 'mysql') {
            return [new DeploymentIssue('unsupported_database', 'database.default')];
        }

        $issues = [];
        $password = $this->string('database.connections.mysql.password');

        if ($password === '' || $this->isPlaceholder($password)) {
            $issues[] = new DeploymentIssue('weak_database_password', 'database.connections.mysql.password');
        }

        $options = $this->config->get('database.connections.mysql.options');
        $ca = is_array($options) ? ($options[PDO::MYSQL_ATTR_SSL_CA] ?? null) : null;

        if (! is_string($ca) || $ca === '') {
            $issues[] = new DeploymentIssue('database_tls_missing', 'database.connections.mysql.options');
        }

        return $issues;
    }

    /**
     * Every Redis connection the app uses (default for queues and sessions,
     * cache for the cache store) must be encrypted: `rediss://` URL, a
     * `tls://` host or `scheme = tls`.
     *
     * @return list<DeploymentIssue>
     */
    private function redisIssues(): array
    {
        $issues = [];

        // Sessions, cache and queues must be shared by every container.
        foreach (['cache.default' => 'redis', 'session.driver' => 'redis', 'queue.default' => 'redis'] as $key => $driver) {
            if ($this->config->get($key) !== $driver) {
                $issues[] = new DeploymentIssue('redis_driver_required', $key);
            }
        }

        foreach (['default', 'cache'] as $connection) {
            $prefix = "database.redis.{$connection}";
            $tls = str_starts_with($this->string("{$prefix}.url"), 'rediss://')
                || str_starts_with($this->string("{$prefix}.host"), 'tls://')
                || $this->config->get("{$prefix}.scheme") === 'tls';

            if (! $tls) {
                $issues[] = new DeploymentIssue('redis_tls_missing', $prefix);
            }
        }

        return $issues;
    }

    /**
     * Web and worker containers share no disk and lose theirs on every
     * deploy, so uploaded material must live in object storage.
     *
     * @return list<DeploymentIssue>
     */
    private function storageIssues(): array
    {
        $disk = $this->string('studyloop.materials.disk');

        if ($this->config->get("filesystems.disks.{$disk}.driver") !== 's3') {
            return [new DeploymentIssue('material_storage_not_shared', 'studyloop.materials.disk')];
        }

        $issues = [];

        foreach (['bucket', 'key', 'secret'] as $field) {
            if (! $this->filled("filesystems.disks.{$disk}.{$field}")) {
                $issues[] = new DeploymentIssue('object_storage_incomplete', "filesystems.disks.{$disk}.{$field}");
            }
        }

        return $issues;
    }

    /**
     * @return list<DeploymentIssue>
     */
    private function broadcastIssues(): array
    {
        if ($this->config->get('broadcasting.default') !== 'reverb') {
            return [];
        }

        $issues = [];

        foreach (['key', 'secret', 'app_id'] as $field) {
            $value = $this->string("broadcasting.connections.reverb.{$field}");

            if ($value === '' || $this->isPlaceholder($value)) {
                $issues[] = new DeploymentIssue('default_reverb_credentials', "broadcasting.connections.reverb.{$field}");
            }
        }

        return $issues;
    }

    /**
     * The CSP must be enforced on a shared server (report-only is for
     * trying a change locally), its extra origins must parse, and the
     * Livewire request limit must stay on.
     *
     * @return list<DeploymentIssue>
     */
    private function securityIssues(): array
    {
        $issues = [];

        if ($this->config->get('studyloop.security.csp.mode') !== 'enforce') {
            $issues[] = new DeploymentIssue('csp_not_enforced', 'studyloop.security.csp.mode');
        }

        try {
            ContentSecurityPolicy::sources($this->string('studyloop.security.csp.connect_src'));
        } catch (InvalidArgumentException) {
            $issues[] = new DeploymentIssue('invalid_csp_source', 'studyloop.security.csp.connect_src');
        }

        $reportUri = $this->string('studyloop.security.csp.report_uri');
        if ($reportUri !== '' && preg_match('/\Ahttps:\/\/[^\s;,]+\z/', $reportUri) !== 1) {
            $issues[] = new DeploymentIssue('invalid_csp_report_uri', 'studyloop.security.csp.report_uri');
        }

        if ((int) $this->config->get('studyloop.security.rate_limits.livewire_requests_per_minute') <= 0) {
            $issues[] = new DeploymentIssue('rate_limit_disabled', 'studyloop.security.rate_limits.livewire_requests_per_minute');
        }

        return $issues;
    }

    /**
     * The public demo publishes its demo password and is reset every night,
     * so it needs a password set (not generated into the log) and the mock
     * model: anyone may type into it.
     *
     * @return list<DeploymentIssue>
     */
    private function publicDemoIssues(string $demoPassword): array
    {
        if ($this->config->get('studyloop.demo.public') !== true) {
            return [];
        }

        $issues = [];

        if ($demoPassword === '') {
            $issues[] = new DeploymentIssue('missing_demo_password', 'studyloop.demo_password');
        }

        if ($this->config->get('studyloop.ai.provider') !== 'mock') {
            $issues[] = new DeploymentIssue('demo_model_not_mock', 'studyloop.ai.provider');
        }

        if (preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $this->string('studyloop.demo.reset_at')) !== 1) {
            $issues[] = new DeploymentIssue('invalid_demo_reset_time', 'studyloop.demo.reset_at');
        }

        return $issues;
    }

    private function isPlaceholder(string $value): bool
    {
        return in_array(mb_strtolower($value), self::LOCAL_PLACEHOLDERS, true);
    }

    private function filled(string $key): bool
    {
        return $this->string($key) !== '';
    }

    private function string(string $key): string
    {
        $value = $this->config->get($key);

        return is_string($value) ? trim($value) : '';
    }
}
