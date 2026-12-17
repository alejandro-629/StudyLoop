<?php

declare(strict_types=1);

namespace App\Support\Demo;

use App\Models\Organization;
use App\Support\Deployment\DeploymentCheck;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use RuntimeException;
use Throwable;

/**
 * Puts the synthetic demo back to its seeded state: every table is dropped
 * and migrated again, then the demo seeders run. Used nightly on the public
 * demo (`demo:reset --yes`, scheduled when STUDYLOOP_PUBLIC_DEMO is on) and
 * by hand locally.
 *
 * Every refusal is decided before anything is deleted, and is reported by
 * code only:
 *
 * - `not_confirmed`: `--yes` was not given;
 * - `production`: APP_ENV is production, whatever else is set;
 * - `not_a_demo`: neither a local/testing environment nor the public demo;
 * - `weak_demo_password`: the public demo has no DEMO_PASSWORD of at least
 *   16 characters (the seeder would print a generated one into the log);
 * - `non_demo_data`: an organization other than the seeded demo ones exists,
 *   so this database holds more than the demo.
 */
final class DemoReset
{
    /** Organizations the demo seeders create (DemoOrganizationsSeeder). */
    public const array DEMO_ORGANIZATIONS = ['northwind-college', 'harbor-tech'];

    public const array LOCAL_ENVIRONMENTS = ['local', 'testing'];

    /** Every refusal code, in the order they are reported. */
    public const array REFUSALS = ['not_confirmed', 'production', 'not_a_demo', 'weak_demo_password', 'non_demo_data'];

    public function __construct(
        private readonly Repository $config,
        private readonly Kernel $artisan,
    ) {}

    public function isPublicDemo(): bool
    {
        return $this->config->get('studyloop.demo.public') === true;
    }

    /**
     * @return list<string> refusal codes; empty when the reset may run
     */
    public function refusals(bool $confirmed): array
    {
        $refusals = [];

        if (! $confirmed) {
            $refusals[] = 'not_confirmed';
        }

        $environment = $this->config->get('app.env');

        if ($environment === 'production') {
            $refusals[] = 'production';
        } elseif (! $this->isPublicDemo() && ! in_array($environment, self::LOCAL_ENVIRONMENTS, true)) {
            $refusals[] = 'not_a_demo';
        }

        if ($this->isPublicDemo()) {
            $password = $this->config->get('studyloop.demo_password');

            if (! is_string($password) || mb_strlen(trim($password)) < DeploymentCheck::MIN_DEMO_PASSWORD_LENGTH) {
                $refusals[] = 'weak_demo_password';
            }
        }

        if ($this->hasNonDemoData()) {
            $refusals[] = 'non_demo_data';
        }

        return $refusals;
    }

    /**
     * Drops and re-creates every table, then seeds the demo. Redis is left
     * alone: on the shared Valkey a cache flush would also empty the queues
     * and Horizon's data. Seeded rows get the same ids every time, so an open
     * session keeps pointing at the same demo account.
     *
     * @param  Closure(string): void  $say
     */
    public function run(Closure $say): void
    {
        foreach ([
            ['migrate:fresh', 'Tables dropped and migrated again.'],
            ['db:seed', 'Demo data seeded.'],
        ] as [$command, $done]) {
            if ($this->artisan->call($command, ['--force' => true]) !== 0) {
                throw new RuntimeException("{$command} failed.");
            }

            $say($done);
        }
    }

    private function hasNonDemoData(): bool
    {
        try {
            return Organization::query()
                ->whereNotIn('slug', self::DEMO_ORGANIZATIONS)
                ->exists();
        } catch (Throwable) {
            // No organizations table yet: an empty database holds no data
            // worth protecting.
            return false;
        }
    }
}
