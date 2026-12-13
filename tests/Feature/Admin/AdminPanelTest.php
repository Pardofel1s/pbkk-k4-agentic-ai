<?php

use App\Filament\Resources\AllowedHosts\Pages\CreateAllowedHost;
use App\Filament\Resources\AllowedHosts\Pages\EditAllowedHost;
use App\Filament\Resources\AllowedHosts\Pages\ListAllowedHosts;
use App\Filament\Resources\Tools\Pages\ListTools;
use App\Filament\Widgets\FindingsBySeverityChart;
use App\Filament\Widgets\PlatformStats;
use App\Filament\Widgets\ScansPerDayChart;
use App\Filament\Widgets\ToolUsageChart;
use App\Models\AllowedHost;
use App\Models\ChatMessage;
use App\Models\Finding;
use App\Models\Scan;
use App\Models\Tool;
use App\Models\ToolCall;
use App\Models\User;
use App\Services\Agent\ToolExecutor;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function portalAdmin(): User
{
    return User::factory()->create()->assignRole('admin');
}

describe('access', function () {
    it('sends guests to the separate admin login', function () {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk();
    });

    it('lets an account with users.manage open every admin page', function (string $url) {
        $this->actingAs(portalAdmin())->get($url)->assertOk();
    })->with(['/admin', '/admin/tools', '/admin/allowed-hosts', '/admin/allowed-hosts/create']);

    it('forbids clients and accounts without a role from the admin portal', function (?string $role, string $url) {
        $user = User::factory()->create();
        if ($role !== null) {
            $user->assignRole($role);
        }

        expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
        $this->actingAs($user)->get($url)->assertForbidden();
    })->with(['client' => 'client', 'no role' => null])
        ->with(['/admin', '/admin/tools', '/admin/allowed-hosts']);
});

describe('tool catalog', function () {
    it('lists tools and lets the admin switch one off and on', function () {
        $this->actingAs(portalAdmin());
        $tool = Tool::factory()->create(['status' => true]);

        Livewire::test(ListTools::class)
            ->assertCanSeeTableRecords([$tool])
            ->call('updateTableColumnState', 'status', (string) $tool->getKey(), false);
        expect($tool->refresh()->status)->toBeFalse();

        Livewire::test(ListTools::class)
            ->call('updateTableColumnState', 'status', (string) $tool->getKey(), true);
        expect($tool->refresh()->status)->toBeTrue();
    });

    it('never lets the admin create or delete a tool', function () {
        $this->actingAs(portalAdmin());

        expect(App\Filament\Resources\Tools\ToolResource::canCreate())->toBeFalse()
            ->and(App\Filament\Resources\Tools\ToolResource::canDelete(Tool::factory()->create()))->toBeFalse();
    });
});

describe('host whitelist', function () {
    it('normalises and saves a new exact host', function () {
        $this->actingAs(portalAdmin());

        Livewire::test(CreateAllowedHost::class)
            ->fillForm(['host' => '  APP.EXAMPLE.TEST  ', 'is_active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $host = AllowedHost::query()->where('host', 'app.example.test')->sole();
        expect($host->is_active)->toBeTrue();
    });

    it('rejects an invalid or duplicate host', function (string $value) {
        $this->actingAs(portalAdmin());
        AllowedHost::factory()->create(['host' => 'app.example.test']);
        $before = AllowedHost::query()->count();

        Livewire::test(CreateAllowedHost::class)
            ->fillForm(['host' => $value])
            ->call('create')
            ->assertHasFormErrors(['host']);

        expect(AllowedHost::query()->count())->toBe($before);
    })->with([
        'url' => 'https://app.example.test',
        'path' => 'app.example.test/login',
        'port' => 'app.example.test:443',
        'wildcard' => '*.example.test',
        'duplicate in another case' => 'APP.EXAMPLE.TEST',
    ]);

    it('keeps the current host valid when editing the same record', function () {
        $this->actingAs(portalAdmin());
        $host = AllowedHost::factory()->create(['host' => 'app.example.test', 'is_active' => true]);

        Livewire::test(EditAllowedHost::class, ['record' => $host->getRouteKey()])
            ->fillForm(['host' => 'app.example.test', 'is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($host->refresh()->is_active)->toBeFalse();
    });

    it('lets the admin disable a host from the table', function () {
        $this->actingAs(portalAdmin());
        $host = AllowedHost::factory()->create(['is_active' => true]);

        Livewire::test(ListAllowedHosts::class)
            ->assertCanSeeTableRecords([$host])
            ->call('updateTableColumnState', 'is_active', (string) $host->getKey(), false);

        expect($host->refresh()->is_active)->toBeFalse();
    });
});

describe('dashboard', function () {
    it('shows platform totals as numbers only', function () {
        $this->actingAs(portalAdmin());
        $scan = Scan::factory()->create();
        Finding::factory()->for($scan)->create(['status' => Finding::OPEN]);
        Finding::factory()->for($scan)->create(['status' => Finding::FIXED]);

        Livewire::test(PlatformStats::class)
            ->assertSee('Total pengguna')
            ->assertSee('Temuan terbuka')
            ->assertSee((string) User::query()->count());
    });

    it('counts scans for each of the last 14 days', function () {
        Scan::factory()->create(['created_at' => now()]);
        Scan::factory()->count(2)->create(['created_at' => now()->subDays(2)]);
        Scan::factory()->create(['created_at' => now()->subDays(30)]);

        $counts = ScansPerDayChart::counts();

        expect($counts)->toHaveCount(14)
            ->and($counts[now()->toDateString()])->toBe(1)
            ->and($counts[now()->subDays(2)->toDateString()])->toBe(2)
            ->and(array_sum($counts))->toBe(3);
    });

    it('groups findings by severity', function () {
        $scan = Scan::factory()->create();
        Finding::factory()->for($scan)->count(2)->create(['severity' => 'high']);
        Finding::factory()->for($scan)->create(['severity' => 'low']);

        expect(FindingsBySeverityChart::counts())->toMatchArray(['high' => 2, 'low' => 1, 'critical' => 0]);
    });

    it('counts successful and failed runs for each tool', function () {
        $tool = Tool::factory()->create();
        $message = ChatMessage::factory()->create();
        ToolCall::factory()->for($tool)->for($message)->count(3)->create(['status' => ToolExecutor::SUCCESS]);
        ToolCall::factory()->for($tool)->for($message)->create(['status' => ToolExecutor::FAILED]);

        $row = ToolUsageChart::tools()->firstWhere('id', $tool->id);

        expect($row->success_count)->toBe(3)
            ->and($row->failed_count)->toBe(1);
    });

    it('renders every dashboard widget for the admin', function (string $widget) {
        $this->actingAs(portalAdmin());

        Livewire::test($widget)->assertOk();
    })->with([PlatformStats::class, ScansPerDayChart::class, FindingsBySeverityChart::class, ToolUsageChart::class]);
});
