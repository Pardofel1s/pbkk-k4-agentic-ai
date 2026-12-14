<?php

use App\Models\AllowedHost;
use App\Models\User;
use Database\Seeders\RolesAndAdminSeeder;

it('shows clients only the active hosts on settings and no whitelist controls on tools', function () {
    $client = User::factory()->create()->assignRole('client');
    $active = AllowedHost::factory()->create(['host' => 'app.example.test', 'is_active' => true]);
    $inactive = AllowedHost::factory()->create(['host' => 'off.example.test', 'is_active' => false]);

    $this->actingAs($client)->get('/settings')->assertOk()
        ->assertSee($active->host)
        ->assertDontSee($inactive->host);
    $this->get('/tools')->assertOk()->assertDontSee('Whitelist host');
});

it('seeds normalized hosts on desktop boot without reactivating existing entries', function () {
    config()->set('llm.allowed_hosts', [' APP.EXAMPLE.TEST ', 'app.example.test', '*.example.test']);

    $this->seed(RolesAndAdminSeeder::class);
    $host = AllowedHost::query()->where('host', 'app.example.test')->sole();
    expect($host->is_active)->toBeTrue();
    $host->update(['is_active' => false]);

    $this->seed(RolesAndAdminSeeder::class);

    expect($host->refresh()->is_active)->toBeFalse()
        ->and(AllowedHost::query()->where('host', $host->host)->count())->toBe(1);
    $this->assertDatabaseMissing('allowed_hosts', ['host' => '*.example.test']);
});
