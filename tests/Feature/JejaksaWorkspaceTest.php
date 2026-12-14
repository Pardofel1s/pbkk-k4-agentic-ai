<?php

use App\Jobs\RunScan;
use App\Models\AllowedHost;
use App\Models\ChatSession;
use App\Models\Comment;
use App\Models\Finding;
use App\Models\Report;
use App\Models\Scan;
use App\Models\ScanProfile;
use App\Models\Target;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

function workspaceUser(string $role): User
{
    return User::factory()->create()->assignRole($role);
}

/**
 * A client's verified target with one completed scan, one finding and one report.
 *
 * @return array{client: User, target: Target, scan: Scan, finding: Finding, report: Report}
 */
function workspaceFixture(): array
{
    Storage::fake('local');
    $client = workspaceUser('client');
    $target = Target::factory()->for($client)->create(['status_verifikasi' => Target::VERIFIED, 'base_url' => 'http://localhost:8000']);
    $scan = Scan::factory()->for($target)->for(ScanProfile::factory()->state(['pengaturan' => ['tools' => ['check_security_headers']]]))->create(['status' => Scan::COMPLETED]);
    $finding = Finding::factory()->for($scan)->create(['status' => Finding::OPEN, 'url_terdampak' => 'http://localhost:8000/']);
    $report = app(App\Actions\GenerateReport::class)->handle($client, $scan);

    return compact('client', 'target', 'scan', 'finding', 'report');
}

test('landing is public and private workspace routes require authentication', function () {
    $this->get('/')->assertOk()->assertSee('Setiap celah,')->assertDontSee('data simulasi');
    foreach (['dashboard', 'targets', 'scans/create', 'findings', 'reports', 'certificates', 'settings', 'tools', 'users', 'agent'] as $path) {
        $this->get('/'.$path)->assertRedirect('/login');
    }
});

test('every workspace page renders real data for each role without demo placeholders', function () {
    ['client' => $client, 'target' => $target, 'scan' => $scan, 'finding' => $finding, 'report' => $report] = workspaceFixture();
    $admin = User::query()->firstWhere('email', config('auth.admin.email'));

    $pages = ['dashboard', 'targets', "targets/{$target->id}", 'scans', "scans/{$scan->id}", 'findings', "findings/{$finding->id}",
        'reports', "reports/{$report->id}", 'certificates', 'vulnerability-types', 'users', 'settings', 'profile'];

    $this->actingAs($client);
    foreach ([...$pages, 'targets/create', 'scan-profiles', 'tools', "executions/{$scan->id}", 'agent'] as $path) {
        $this->get('/'.$path)->assertOk()->assertDontSee('Mode demo')->assertDontSee('simulasi')->assertDontSee('CONTOH');
    }

    // The Client area is not the admin's: every page sends the admin to the admin portal.
    $this->actingAs($admin);
    foreach ([...$pages, 'targets/create', 'scan-profiles', 'tools', "executions/{$scan->id}", 'agent'] as $path) {
        $this->get('/'.$path)->assertRedirect('/admin');
    }

    $this->actingAs($client)->get('/targets/'.$target->id)->assertSee($target->base_url);
    $this->get("/scans/{$scan->id}?tab=logs")->assertOk()->assertSee('Aktivitas tool');
    $this->get('/targets/999999')->assertNotFound();
    $this->get('/targets/abc')->assertNotFound();
});

test('clients cannot access another client records using URLs or workspace actions', function () {
    ['scan' => $scan, 'finding' => $finding, 'report' => $report, 'target' => $target, 'client' => $owner] = workspaceFixture();
    $session = ChatSession::factory()->for($owner)->create();
    $this->actingAs(workspaceUser('client'));

    foreach (["targets/{$target->id}", "scans/{$scan->id}", "findings/{$finding->id}", "reports/{$report->id}", "executions/{$scan->id}", "chat-sessions/{$session->id}"] as $path) {
        $this->get('/'.$path)->assertForbidden();
    }

    foreach ([['targets', $target->id], ['scans', $scan->id], ['findings', $finding->id], ['reports', $report->id], ['executions', $scan->id]] as [$area, $id]) {
        Volt::test('pages.workspace', ['area' => $area, 'record' => (string) $id])->assertForbidden();
    }

    $this->get('/targets')->assertOk()->assertDontSee($target->nama);
});

test('/chat now points to the live agent', function () {
    $this->actingAs(workspaceUser('client'));
    $this->get('/chat')->assertRedirect('/agent');
    $this->get('/chat/1')->assertRedirect('/agent');
});

test('admin cannot open the scan wizard or start an agent session', function () {
    $this->actingAs(User::query()->firstWhere('email', config('auth.admin.email')));

    $this->get('/scans/create')->assertRedirect('/admin');
    Volt::test('agent.chat')->call('startSession')->assertForbidden();
});

test('clients register verified targets with scope rules; html is escaped, bad patterns and unlisted hosts are refused', function () {
    AllowedHost::factory()->create(['host' => 'app.test']);
    $client = workspaceUser('client');
    $this->actingAs($client);

    Volt::test('pages.workspace', ['area' => 'target-create'])
        ->set('targetForm.base_url', 'javascript:alert(1)')->call('saveTarget')->assertHasErrors(['targetForm.nama', 'targetForm.base_url']);
    Volt::test('pages.workspace', ['area' => 'target-create'])
        ->set('targetForm', ['nama' => 'X', 'base_url' => 'https://app.test', 'lingkungan' => 'staging', 'include' => 'evil host!', 'exclude' => ''])
        ->call('saveTarget')->assertHasErrors('targetForm.include');
    Volt::test('pages.workspace', ['area' => 'target-create'])
        ->set('targetForm', ['nama' => 'X', 'base_url' => 'https://unlisted.test', 'lingkungan' => 'staging', 'include' => '', 'exclude' => ''])
        ->call('saveTarget')->assertHasErrors('base_url');
    expect($client->targets()->exists())->toBeFalse();
    Volt::test('pages.workspace', ['area' => 'target-create'])
        ->set('targetForm', ['nama' => '<script>alert(1)</script>', 'base_url' => 'https://app.test/', 'lingkungan' => 'uat', 'include' => "api.app.test\n*.cdn.app.test", 'exclude' => 'pay.app.test'])
        ->call('saveTarget')->assertHasNoErrors()->assertRedirect();

    $target = $client->targets()->with('targetScopeRules')->sole();
    expect($target->status_verifikasi)->toBe(Target::VERIFIED)
        ->and($target->base_url)->toBe('https://app.test')
        ->and($target->targetScopeRules->pluck('tipe', 'pola_domain')->all())->toBe(['api.app.test' => 'include', '*.cdn.app.test' => 'include', 'pay.app.test' => 'exclude']);
    $this->get('/targets')->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);

    $this->actingAs(User::factory()->create());
    Volt::test('pages.workspace', ['area' => 'target-create'])->assertForbidden();
});

test('owners edit, add test accounts to and delete their verified targets; other clients cannot reach them', function () {
    AllowedHost::factory()->create(['host' => 'app.test']);
    AllowedHost::factory()->create(['host' => 'new.app.test']);
    $client = workspaceUser('client');
    $target = Target::factory()->for($client)->create(['status_verifikasi' => Target::VERIFIED, 'base_url' => 'https://app.test']);
    $page = fn () => Volt::test('pages.workspace', ['area' => 'targets', 'record' => (string) $target->id]);
    $form = ['nama' => 'Portal Baru', 'base_url' => 'https://new.app.test', 'lingkungan' => 'uat', 'include' => '', 'exclude' => ''];
    $account = ['label_role' => 'nasabah', 'username' => 'budi', 'password' => 'Rahasia#123'];

    // Another client is refused before the page loads, so no edit, test account or delete can reach the target.
    $this->actingAs(workspaceUser('client'));
    $this->get("/targets/{$target->id}")->assertForbidden();
    $page()->assertForbidden();
    expect($target->fresh()->nama)->not->toBe('Portal Baru')->and($target->targetTestAccounts()->exists())->toBeFalse();

    $this->actingAs($client);
    $page()->set('targetForm', ['base_url' => 'https://unlisted.test'] + $form)->call('saveTarget')->assertHasErrors('base_url');
    expect($target->fresh()->base_url)->toBe('https://app.test');

    $page()->set('targetForm', $form)->call('saveTarget')->assertHasNoErrors()->assertRedirect();
    $page()->set('accountForm', $account)->call('addAccount')->assertHasNoErrors();
    expect($target->fresh())->nama->toBe('Portal Baru')->base_url->toBe('https://new.app.test')
        ->and($target->targetTestAccounts()->count())->toBe(1);

    $page()->call('deleteTarget')->assertRedirect();
    expect(Target::query()->find($target->id))->toBeNull();
});

test('a target with scan history keeps its address and scope, but its name can change even with CRLF scope text', function () {
    ['client' => $client, 'target' => $target] = workspaceFixture();
    // localhost is already on the seeded allowlist.
    AllowedHost::factory()->create(['host' => 'other.test']);
    $target->targetScopeRules()->createMany([
        ['pola_domain' => 'api.localhost', 'tipe' => 'include'],
        ['pola_domain' => '*.cdn.localhost', 'tipe' => 'include'],
    ]);
    $form = ['nama' => 'Nama Baru', 'base_url' => 'http://localhost:8000', 'lingkungan' => 'staging', 'include' => "api.localhost\r\n*.cdn.localhost\r\n", 'exclude' => ''];
    $page = fn () => Volt::test('pages.workspace', ['area' => 'targets', 'record' => (string) $target->id]);
    $this->actingAs($client);

    $page()->set('targetForm', ['base_url' => 'https://other.test'] + $form)->call('saveTarget')->assertHasErrors('base_url');
    $page()->set('targetForm', ['include' => 'api.localhost'] + $form)->call('saveTarget')->assertHasErrors('base_url');
    expect($target->fresh()->base_url)->toBe('http://localhost:8000')->and($target->targetScopeRules()->count())->toBe(2);

    $page()->set('targetForm', $form)->call('saveTarget')->assertHasNoErrors()->assertRedirect();
    expect($target->fresh()->nama)->toBe('Nama Baru')
        ->and($target->scans()->count())->toBe(1)
        ->and($target->targetScopeRules()->count())->toBe(2);
});

test('test account passwords are stored encrypted and never rendered', function () {
    $client = workspaceUser('client');
    $target = Target::factory()->for($client)->create(['status_verifikasi' => Target::PENDING]);
    $this->actingAs($client);

    Volt::test('pages.workspace', ['area' => 'targets', 'record' => (string) $target->id])
        ->set('accountForm', ['label_role' => 'nasabah', 'username' => 'budi', 'password' => 'Rahasia#123'])
        ->call('addAccount')->assertHasNoErrors();

    expect(Illuminate\Support\Facades\DB::table('target_test_accounts')->value('encrypted_password'))->not->toContain('Rahasia#123');
    $this->get("/targets/{$target->id}?tab=accounts")->assertSee('budi')->assertDontSee('Rahasia#123');
});

test('the scan wizard queues a real scan only on verified targets after acknowledgement', function () {
    Bus::fake();
    $client = workspaceUser('client');
    $pending = Target::factory()->for($client)->create(['status_verifikasi' => Target::PENDING]);
    $target = Target::factory()->for($client)->create(['status_verifikasi' => Target::VERIFIED, 'base_url' => 'http://localhost:8000']);
    $unlisted = Target::factory()->for($client)->create(['base_url' => 'https://unlisted.test']);
    $profile = ScanProfile::factory()->create(['pengaturan' => ['tools' => ['check_security_headers']]]);
    $this->actingAs($client);

    $wizard = Volt::test('pages.workspace', ['area' => 'scan-create']);
    $wizard->set('targetId', $pending->id)->call('nextStep')->assertHasErrors('targetId');
    $wizard->set('targetId', $unlisted->id)->set('profileId', $profile->id)->set('acknowledged', true)->call('startScan')->assertHasErrors('target');
    expect(Scan::query()->count())->toBe(0);
    $wizard->set('acknowledged', false);
    $wizard->set('targetId', $target->id)->set('profileId', $profile->id)->call('startScan')->assertHasErrors('acknowledged');
    $wizard->set('acknowledged', true)->call('startScan')->assertHasNoErrors()->assertRedirect();

    $scan = Scan::query()->sole();
    expect($scan->target_id)->toBe($target->id)->and($scan->status)->toBe(Scan::QUEUED);
    Bus::assertDispatched(RunScan::class);
});

test('rejects a private profile ID in the wizard or scan action', function () {
    Bus::fake();
    $client = workspaceUser('client');
    $owner = workspaceUser('client');
    $target = Target::factory()->for($client)->create(['status_verifikasi' => Target::VERIFIED]);
    $foreign = $owner->scanProfiles()->create(['nama' => 'Profil B pribadi', 'tipe' => 'quick']);
    $legacy = ScanProfile::factory()->create(['nama' => 'Profil lama tanpa pemilik', 'is_builtin' => false]);

    $this->actingAs($client);
    Volt::test('pages.workspace', ['area' => 'scan-profiles'])
        ->assertSee('Baseline Web')->assertDontSee($foreign->nama)->assertDontSee($legacy->nama);
    Volt::test('pages.workspace', ['area' => 'scan-create'])
        ->set('targetId', $target->id)->set('profileId', $foreign->id)
        ->set('acknowledged', true)->call('startScan')->assertForbidden();
    expect(fn () => app(App\Actions\StartScan::class)->handle($client, $target, $foreign->id))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    Bus::assertNothingDispatched();

    $this->actingAs($owner);
    Volt::test('pages.workspace', ['area' => 'scan-profiles'])->assertSee($foreign->nama);
});

test('permitted owners cancel running scans and re-test completed ones', function () {
    Bus::fake();
    ['scan' => $scan, 'client' => $client] = workspaceFixture();
    $running = Scan::factory()->for($scan->target)->for($scan->scanProfile)->create(['status' => Scan::RUNNING]);
    $this->actingAs($client);

    Volt::test('pages.workspace', ['area' => 'scans', 'record' => (string) $running->id])->call('cancelScan');
    expect($running->fresh()->status)->toBe(Scan::CANCELLED);

    Volt::test('pages.workspace', ['area' => 'scans', 'record' => (string) $scan->id])->call('retryScan')->assertRedirect();
    expect(Scan::query()->latest('id')->first()->retest_of_id)->toBe($scan->id);
});

test('clients review and comment on their findings, and fixed is left to re-tests', function () {
    ['client' => $client, 'finding' => $finding] = workspaceFixture();
    $this->actingAs($client);
    Volt::test('pages.workspace', ['area' => 'findings', 'record' => (string) $finding->id])
        ->set('reviewStatus', Finding::FIXED)->call('saveReview')->assertHasErrors('reviewStatus')
        ->set('reviewStatus', Finding::CONFIRMED)->call('saveReview')->assertHasNoErrors();
    expect($finding->fresh()->status)->toBe(Finding::CONFIRMED);

    Volt::test('pages.workspace', ['area' => 'findings', 'record' => (string) $finding->id])
        ->set('comment', 'Sudah kami **patch** <script>x</script>')->call('addComment')->assertHasNoErrors();

    $comment = Comment::query()->sole();
    expect($comment->user_id)->toBe($client->id);
    $this->get("/findings/{$finding->id}")->assertSee('<strong>patch</strong>', false)->assertDontSee('<script>x</script>', false);
});

test('reports get new versions and download as the stored html snapshot', function () {
    ['scan' => $scan, 'report' => $report, 'client' => $client] = workspaceFixture();
    $this->actingAs($client);

    Volt::test('pages.workspace', ['area' => 'reports', 'record' => (string) $report->id])->call('generateReport')->assertRedirect();
    expect($scan->reports()->max('versi'))->toBe(2);

    Volt::test('pages.workspace', ['area' => 'reports', 'record' => (string) $report->id])
        ->call('downloadReport')->assertFileDownloaded("jejaksa-scan-{$scan->id}-v1.html");
});

test('admins issue certificates only for clean re-tests', function () {
    ['scan' => $scan, 'client' => $owner] = workspaceFixture();
    $retest = Scan::factory()->for($scan->target)->for($scan->scanProfile)->create(['status' => Scan::COMPLETED, 'retest_of_id' => $scan->id]);
    $dirty = Scan::factory()->for($scan->target)->for($scan->scanProfile)->create(['status' => Scan::COMPLETED, 'retest_of_id' => $scan->id]);
    Finding::factory()->for($dirty)->create(['status' => Finding::OPEN]);

    $this->actingAs(User::query()->firstWhere('email', config('auth.admin.email')));
    Volt::test('pages.workspace', ['area' => 'certificates'])->call('issueCertificate', $dirty->id)->assertHasErrors('scan');
    Volt::test('pages.workspace', ['area' => 'certificates'])->call('issueCertificate', $retest->id)->assertHasNoErrors();
    expect($retest->certificate()->exists())->toBeTrue();
    $this->actingAs($owner)->get('/certificates')->assertSee($retest->certificate->nomor);

    $this->actingAs(workspaceUser('client'));
    Volt::test('pages.workspace', ['area' => 'certificates'])->call('issueCertificate', $dirty->id)->assertForbidden();
});

test('only admins toggle tools and clients create their own scan profiles', function () {
    $admin = User::query()->firstWhere('email', config('auth.admin.email'));
    $this->actingAs($admin);
    Volt::test('pages.workspace', ['area' => 'tools'])->assertSee('check_security_headers');
    $tool = Tool::query()->firstWhere('nama', 'check_security_headers');
    Volt::test('pages.workspace', ['area' => 'tools'])->call('toggleTool', $tool->id);
    expect($tool->fresh()->status)->toBeFalse();
    $client = workspaceUser('client');
    $this->actingAs($client);
    Volt::test('pages.workspace', ['area' => 'tools'])->call('toggleTool', $tool->id)->assertForbidden();
    Volt::test('pages.workspace', ['area' => 'scan-profiles'])
        ->set('profileForm', ['nama' => 'Cepat', 'tipe' => 'quick', 'deskripsi' => '', 'tools' => ['not_a_tool']])->call('saveProfile')->assertHasErrors('profileForm.tools.0')
        ->set('profileForm.tools', ['check_cookie_flags'])->call('saveProfile')->assertHasNoErrors();
    expect($client->scanProfiles()->sole()->pengaturan)->toBe(['tools' => ['check_cookie_flags']]);
});
