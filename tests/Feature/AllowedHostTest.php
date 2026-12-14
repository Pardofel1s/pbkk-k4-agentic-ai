<?php

use App\Models\AllowedHost;
use App\Models\User;
use Database\Seeders\RolesAndAdminSeeder;
use Livewire\Volt\Volt;

it('lets an admin add, disable and re-enable an exact host', function () {
    $admin = User::factory()->create()->assignRole('admin');
    $client = User::factory()->create()->assignRole('client');
    // Clients see the active hosts on /settings; admins are kept out of the Client area.
    $settingsAsClient = function () use ($admin, $client) {
        $response = $this->actingAs($client)->get('/settings')->assertOk();
        $this->actingAs($admin);

        return $response;
    };
    $this->actingAs($admin);

    $tools = Volt::test('pages.workspace', ['area' => 'tools'])
        ->set('newAllowedHost', '  APP.EXAMPLE.TEST  ')
        ->call('addAllowedHost')
        ->assertHasNoErrors()
        ->assertSee('app.example.test');

    $host = AllowedHost::query()->where('host', 'app.example.test')->sole();
    expect($host->host)->toBe('app.example.test')
        ->and($host->is_active)->toBeTrue();

    $settingsAsClient()->assertSee($host->host);
    $tools->call('setAllowedHostStatus', $host->id, false)->assertHasNoErrors();
    expect($host->refresh()->is_active)->toBeFalse();
    $settingsAsClient()->assertDontSee($host->host);

    $tools->call('setAllowedHostStatus', $host->id, true)->assertHasNoErrors();
    expect($host->refresh()->is_active)->toBeTrue();
});

it('rejects an invalid or duplicate host with a clear message', function (string $value, string $message) {
    $this->actingAs(User::factory()->create()->assignRole('admin'));
    $existing = AllowedHost::factory()->create(['host' => 'app.example.test', 'is_active' => false]);
    $before = AllowedHost::query()->count();

    Volt::test('pages.workspace', ['area' => 'tools'])
        ->set('newAllowedHost', $value)
        ->call('addAllowedHost')
        ->assertHasErrors('newAllowedHost')
        ->assertSee($message);

    expect(AllowedHost::query()->count())->toBe($before)
        ->and($existing->refresh()->is_active)->toBeFalse();
})->with([
    'url' => ['https://app.example.test', 'tanpa skema, path, port, atau wildcard'],
    'path' => ['app.example.test/login', 'tanpa skema, path, port, atau wildcard'],
    'port' => ['app.example.test:443', 'tanpa skema, path, port, atau wildcard'],
    'IPv6 with port' => ['[::1]:443', 'tanpa skema, path, port, atau wildcard'],
    'wildcard' => ['*.example.test', 'tanpa skema, path, port, atau wildcard'],
    'duplicate' => ['APP.EXAMPLE.TEST', 'Host ini sudah terdaftar.'],
]);

it('forbids non-admins from adding hosts or changing their status', function (?string $role) {
    $user = User::factory()->create();
    if ($role !== null) {
        $user->assignRole($role);
    }
    $this->actingAs($user);
    $host = AllowedHost::factory()->create();

    Volt::test('pages.workspace', ['area' => 'tools'])
        ->assertDontSee('Whitelist host')
        ->set('newAllowedHost', 'blocked.example.test')
        ->call('addAllowedHost')
        ->assertForbidden();

    Volt::test('pages.workspace', ['area' => 'tools'])
        ->call('setAllowedHostStatus', $host->id, false)
        ->assertForbidden();

    $this->assertDatabaseMissing('allowed_hosts', ['host' => 'blocked.example.test']);
    expect($host->refresh()->is_active)->toBeTrue();
})->with(['client', null]);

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
