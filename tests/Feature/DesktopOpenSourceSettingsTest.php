<?php

use App\Actions\CreateTarget;
use App\Models\AllowedHost;
use App\Models\Scan;
use App\Models\Target;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

describe('direct target registration with ownership confirmation', function () {
    beforeEach(fn () => config()->set('nativephp-internal.running', true));

    it('automatically activates the target host when ownership confirmation is checked', function () {
        $client = User::factory()->create()->assignRole('client');
        $this->actingAs($client);

        // Without confirmation, an unlisted host is still refused.
        Volt::test('pages.workspace', ['area' => 'target-create'])
            ->set('targetForm', [
                'nama' => 'Staging Pribadi',
                'base_url' => 'https://my-staging.local.test',
                'lingkungan' => 'staging',
                'include' => '',
                'exclude' => '',
                'confirm_ownership' => false,
            ])
            ->call('saveTarget')
            ->assertHasErrors('base_url');

        expect(AllowedHost::query()->where('host', 'my-staging.local.test')->exists())->toBeFalse();

        // With explicit ownership confirmation, the host is activated locally and target is created verified.
        Volt::test('pages.workspace', ['area' => 'target-create'])
            ->set('targetForm', [
                'nama' => 'Staging Pribadi',
                'base_url' => 'https://MY-STAGING.LOCAL.TEST/',
                'lingkungan' => 'staging',
                'include' => '',
                'exclude' => '',
                'confirm_ownership' => true,
            ])
            ->call('saveTarget')
            ->assertHasNoErrors()
            ->assertRedirect();

        $allowed = AllowedHost::query()->where('host', 'my-staging.local.test')->sole();
        $target = $client->targets()->sole();

        expect($allowed->is_active)->toBeTrue()
            ->and($target->status_verifikasi)->toBe(Target::VERIFIED)
            ->and($target->base_url)->toBe('https://MY-STAGING.LOCAL.TEST');
    });

    it('auto-activates a new host on target edit when confirmed, while keeping scanned targets locked', function () {
        $client = User::factory()->create()->assignRole('client');
        AllowedHost::factory()->create(['host' => 'old.local.test', 'is_active' => true]);
        $target = Target::factory()->for($client)->create([
            'base_url' => 'https://old.local.test',
            'status_verifikasi' => Target::VERIFIED,
        ]);

        $this->actingAs($client);

        Volt::test('pages.workspace', ['area' => 'targets', 'record' => (string) $target->id])
            ->set('targetForm', [
                'nama' => $target->nama,
                'base_url' => 'https://updated.local.test',
                'lingkungan' => 'uat',
                'include' => '',
                'exclude' => '',
                'confirm_ownership' => true,
            ])
            ->call('saveTarget')
            ->assertHasNoErrors()
            ->assertRedirect();

        expect($target->refresh()->base_url)->toBe('https://updated.local.test')
            ->and(AllowedHost::query()->where('host', 'updated.local.test')->sole()->is_active)->toBeTrue();

        // Once a target has scan history, changing base_url must still be blocked even with confirm_ownership.
        Scan::factory()->for($target)->create();

        Volt::test('pages.workspace', ['area' => 'targets', 'record' => (string) $target->id])
            ->set('targetForm', [
                'nama' => $target->nama,
                'base_url' => 'https://locked.local.test',
                'lingkungan' => 'uat',
                'include' => '',
                'exclude' => '',
                'confirm_ownership' => true,
            ])
            ->call('saveTarget')
            ->assertHasErrors('base_url');

        expect($target->refresh()->base_url)->toBe('https://updated.local.test')
            ->and(AllowedHost::query()->where('host', 'locked.local.test')->exists())->toBeFalse();
    });
});

describe('in-app tool and host toggles for desktop personalisation', function () {
    beforeEach(fn () => config()->set('nativephp-internal.running', true));

    it('lets a client with chat.use toggle registered tools from /settings and /tools', function () {
        $client = User::factory()->create()->assignRole('client');
        $this->actingAs($client);

        // Visiting tools initializes registered tool rows in the database.
        Volt::test('pages.workspace', ['area' => 'tools'])->assertOk();
        $tool = Tool::query()->where('nama', 'check_security_headers')->sole();
        expect($tool->status)->toBeTrue();

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->call('toggleTool', $tool->id)
            ->assertHasNoErrors();
        expect($tool->refresh()->status)->toBeFalse();

        Volt::test('pages.workspace', ['area' => 'tools'])
            ->call('toggleTool', $tool->id)
            ->assertHasNoErrors();
        expect($tool->refresh()->status)->toBeTrue();
    });

    it('lets a client with chat.use revoke and re-enable local allowed hosts from /settings', function () {
        $client = User::factory()->create()->assignRole('client');
        $host = AllowedHost::factory()->create(['host' => 'staging.local.test', 'is_active' => true]);
        $this->actingAs($client);

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->assertSee('staging.local.test')
            ->call('toggleAllowedHost', $host->id)
            ->assertHasNoErrors();
        expect($host->refresh()->is_active)->toBeFalse();

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->call('toggleAllowedHost', $host->id)
            ->assertHasNoErrors();
        expect($host->refresh()->is_active)->toBeTrue();
    });

    it('forbids unprivileged users without chat.use or users.manage from toggling tools or hosts', function () {
        $unprivileged = User::factory()->create();
        $tool = Tool::factory()->create(['nama' => 'check_security_headers', 'status' => true]);
        $host = AllowedHost::factory()->create(['host' => 'protected.local.test', 'is_active' => true]);

        $this->actingAs($unprivileged);

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->call('toggleTool', $tool->id)
            ->assertForbidden();

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->call('toggleAllowedHost', $host->id)
            ->assertForbidden();

        expect($tool->refresh()->status)->toBeTrue()
            ->and($host->refresh()->is_active)->toBeTrue();
    });
});

describe('Client settings in web mode', function () {
    beforeEach(function () {
        config()->set('nativephp-internal.running', false);
        $this->actingAs(User::factory()->create()->assignRole('client'));
    });

    it('shows a read-only tool catalog and denies settings mutations', function () {
        Http::fake();
        $tool = Tool::factory()->create(['nama' => 'check_security_headers', 'status' => true]);
        $host = AllowedHost::factory()->create(['host' => 'protected.local.test', 'is_active' => true]);

        $this->get('/settings')
            ->assertOk()
            ->assertDontSee('Simpan konfigurasi AI')
            ->assertDontSee('wire:click="toggleAllowedHost', false);

        $this->get('/tools')
            ->assertOk()
            ->assertSee($tool->nama)
            ->assertDontSee('wire:click="toggleTool', false);

        foreach ([
            'saveLlmSettings' => [],
            'testLlmConnection' => [],
            'clearStoredLlmApiKey' => [],
            'toggleTool' => [$tool->id],
            'toggleAllowedHost' => [$host->id],
        ] as $action => $args) {
            Volt::test('pages.workspace', ['area' => 'settings'])
                ->call($action, ...$args)
                ->assertForbidden();
        }

        expect($tool->refresh()->status)->toBeTrue()
            ->and($host->refresh()->is_active)->toBeTrue();
        $this->assertDatabaseCount('llm_settings', 0);
        Http::assertNothingSent();
    });

    it('ignores ownership confirmation when creating or editing targets on the web', function (?string $area) {
        Http::fake();
        $params = ['area' => $area ?? 'target-create'];
        if ($area !== null) {
            $target = Target::factory()->for(auth()->user())->create(['base_url' => 'https://localhost']);
            $params['record'] = (string) $target->id;
        }

        Volt::test('pages.workspace', $params)
            ->assertDontSeeHtml('id="target-confirm-ownership"')
            ->set('targetForm', [
                'nama' => 'Target di luar daftar izin',
                'base_url' => 'https://google.com',
                'lingkungan' => 'staging',
                'include' => '',
                'exclude' => '',
                'confirm_ownership' => true,
            ])
            ->call('saveTarget')
            ->assertHasErrors('base_url');

        $this->assertDatabaseMissing('allowed_hosts', ['host' => 'google.com']);
        $this->assertDatabaseMissing('targets', ['base_url' => 'https://google.com']);
        Http::assertNothingSent();
    })->with(['create' => null, 'edit' => 'targets']);

    it('enforces the same whitelist when calling CreateTarget directly on the web', function () {
        Http::fake();

        expect(fn () => app(CreateTarget::class)->handle(auth()->user(), [
            'nama' => 'Target di luar daftar izin',
            'base_url' => 'https://google.com',
            'lingkungan' => 'staging',
            'confirm_ownership' => true,
        ]))->toThrow(ValidationException::class);

        $this->assertDatabaseMissing('allowed_hosts', ['host' => 'google.com']);
        Http::assertNothingSent();
    });
});

describe('NativePHP desktop auto-login and streamlined chrome', function () {
    it('auto-logs in the local desktop user when running inside NativePHP while keeping web auth intact', function () {
        config(['nativephp-internal.running' => false]);
        $this->get('/dashboard')->assertRedirect('/login');

        config(['nativephp-internal.running' => true]);
        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Pengguna Lokal')
            ->assertDontSee('Pengguna & akses');

        $local = User::query()->where('email', App\Http\Middleware\AutoLoginDesktopUser::LOCAL_EMAIL)->sole();
        $this->assertAuthenticatedAs($local);
        expect($local->can('chat.use'))->toBeTrue()
            ->and($local->can('scans.run'))->toBeTrue();
    });

    it('respects explicit logout in desktop mode so users can still reach /login', function () {
        config(['nativephp-internal.running' => true]);
        $this->get('/dashboard')->assertOk();

        app(App\Livewire\Actions\Logout::class)();

        $this->assertGuest();
        expect(session('desktop_logged_out'))->toBeTrue();
        $this->get('/dashboard')->assertRedirect('/login');
    });
});
