<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;

afterEach(function (): void {
    TrustProxies::flushState();
});

function bootWithTrustedProxies(?string $setting): void
{
    TrustProxies::flushState();
    config(['studyloop.trusted_proxies' => $setting]);
    (new AppServiceProvider(app()))->boot();
}

it('follows the load balancer when every proxy is trusted', function (): void {
    bootWithTrustedProxies('*');

    $this->get('/dashboard', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'staging.studyloop.example.org'])
        ->assertRedirect('https://staging.studyloop.example.org/login');
});

it('trusts only the listed addresses', function (): void {
    bootWithTrustedProxies(' 10.0.0.0/8 , ,192.0.2.7 ');

    $this->get('/dashboard', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example'])
        ->assertRedirect(url('/login'));

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.7'])
        ->get('/dashboard', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'staging.studyloop.example.org'])
        ->assertRedirect('https://staging.studyloop.example.org/login');
});

it('ignores forwarded headers when nothing is configured', function (): void {
    bootWithTrustedProxies(null);

    $this->get('/dashboard', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example'])
        ->assertRedirect(url('/login'));
});
