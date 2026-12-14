<?php

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\Pages\Login as AdminLogin;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Livewire\Volt\Volt;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

describe('logins', function () {
    it('lets a signed-in client confirm the switch to the admin login', function () {
        $client = User::factory()->create()->assignRole('client');
        $this->actingAs($client)->withSession(['switch-test' => true]);

        // The desktop menu opens this same login route.
        $this->get(route('filament.admin.auth.login'))
            ->assertOk()
            ->assertSee('Keluar dan lanjut ke login Admin')
            ->assertSee(route('admin.switch'))
            ->assertSee('name="_token"', false);
        $this->assertAuthenticatedAs($client);

        $this->get(route('admin.switch'))->assertMethodNotAllowed();
        $this->assertAuthenticatedAs($client);

        $this->post(route('admin.switch'))
            ->assertRedirectToRoute('filament.admin.auth.login')
            ->assertSessionMissing('switch-test');
        $this->assertGuest();

        $this->get(route('filament.admin.auth.login'))
            ->assertOk()
            ->assertDontSee('Keluar dan lanjut ke login Admin');
    });

    it('keeps an authenticated admin in the admin portal when opening admin login', function () {
        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin)->get(route('filament.admin.auth.login'))->assertRedirect('/admin');
        $this->post(route('admin.switch'))->assertForbidden();
        $this->assertAuthenticatedAs($admin);
    });

    it('refuses an admin on the client login and points to /admin/login', function () {
        $admin = User::factory()->create()->assignRole('admin');

        Volt::test('pages.auth.login')
            ->set('form.email', $admin->email)
            ->set('form.password', 'password')
            ->call('login')
            ->assertHasErrors(['form.email' => 'Akun Admin masuk lewat halaman /admin/login.']);

        $this->assertGuest();
    });

    it('does not tell a wrong admin password apart from any other failed login', function () {
        $admin = User::factory()->create()->assignRole('admin');

        Volt::test('pages.auth.login')
            ->set('form.email', $admin->email)
            ->set('form.password', 'wrong-password')
            ->call('login')
            ->assertHasErrors(['form.email' => trans('auth.failed')]);
    });

    it('still lets a client log in on the client login', function () {
        $client = User::factory()->create()->assignRole('client');

        Volt::test('pages.auth.login')
            ->set('form.email', $client->email)
            ->set('form.password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($client);
    });

    it('refuses a client on the admin login', function () {
        $client = User::factory()->create()->assignRole('client');

        Livewire::test(AdminLogin::class)
            ->set('data.email', $client->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasErrors('data.email');

        $this->assertGuest();
    });
});

it('sends an admin who is logged in out of the Client area to the admin portal', function (string $path) {
    $this->actingAs(User::factory()->create()->assignRole('admin'))
        ->get($path)
        ->assertRedirect('/admin');
})->with(['/dashboard', '/targets', '/agent', '/users', '/settings', '/profile']);

describe('users page', function () {
    it('lists every account for the admin and lets them delete others but not themselves', function () {
        $admin = User::factory()->create()->assignRole('admin');
        $client = User::factory()->create()->assignRole('client');
        $this->actingAs($admin);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$admin, $client])
            ->assertActionHidden(TestAction::make(DeleteAction::class)->table($admin))
            ->callAction(TestAction::make(DeleteAction::class)->table($client));

        expect(User::query()->find($client->id))->toBeNull()
            ->and(User::query()->find($admin->id))->not->toBeNull();
    });

    it('is not reachable for clients', function () {
        $this->actingAs(User::factory()->create()->assignRole('client'))
            ->get('/admin/users')
            ->assertForbidden();
    });
});
