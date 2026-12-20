<?php

use App\Models\AllowedHost;
use App\Services\Scan\TargetHostCheck;

it('keeps build-time caches and secrets out of the NativePHP bundle', function () {
    expect(config('nativephp.cleanup_exclude_files'))
        ->toContain('bootstrap/cache/*.php')
        ->and(config('nativephp.cleanup_env_keys'))
        ->toContain('LLM_API_KEY', 'ADMIN_PASSWORD', 'DEMO_CLIENT_PASSWORD');
});

it('documents DEBUGBAR_ENABLED=false in the example environment file', function () {
    expect(file_get_contents(base_path('.env.example')))->toContain('DEBUGBAR_ENABLED=false');
});

it('points desktop users to local controls when a host is missing or inactive, while web still points to Admin', function () {
    config(['nativephp-internal.running' => true]);
    $check = app(TargetHostCheck::class);

    expect($check->rejectionReason('https://missing.local.test'))
        ->toContain('belum ada di whitelist')
        ->toContain('konfirmasi kepemilikan')
        ->not->toContain('Minta Admin');

    AllowedHost::factory()->create(['host' => 'off.local.test', 'is_active' => false]);

    expect($check->rejectionReason('https://off.local.test'))
        ->toContain('dinonaktifkan')
        ->toContain('Pengaturan')
        ->not->toContain('Minta Admin');

    config(['nativephp-internal.running' => false]);

    expect($check->rejectionReason('https://missing.local.test'))->toContain('Minta Admin')
        ->and($check->rejectionReason('https://off.local.test'))->toContain('Minta Admin');
});
