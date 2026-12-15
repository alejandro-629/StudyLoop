<?php

declare(strict_types=1);

namespace App\Support\Deployment;

/**
 * One refused setting: a stable code and the config key it concerns. Never
 * carries the value itself.
 */
final readonly class DeploymentIssue
{
    public function __construct(
        public string $code,
        public string $key,
    ) {}
}
