<?php

use App\Actions\AnalyzeReport;
use App\Actions\GenerateReport;
use App\Actions\StartScan;
use App\Jobs\RunScan;
use App\Models\AllowedHost;
use App\Models\Comment;
use App\Models\Finding;
use App\Models\Scan;
use App\Models\ScanProfile;
use App\Models\Target;
use App\Models\Tool;
use App\Models\User;
use App\Services\Scan\FindingRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

function scanClient(): User
{
    return User::factory()->create()->assignRole('client');
}

function scanTarget(?User $owner = null, string $status = Target::VERIFIED): Target
{
    return Target::factory()->for($owner ?? User::factory())->create(['base_url' => 'http://localhost:8000', 'status_verifikasi' => $status]);
}

function webProfile(array $tools = ['check_security_headers', 'check_cookie_flags', 'check_csrf_token']): ScanProfile
{
    return ScanProfile::factory()->create(['pengaturan' => ['tools' => $tools]]);
}

function scanEngineFinding(Scan $scan, string $slug, string $parameter): Finding
{
    $rules = app(FindingRules::class);

    return $scan->findings()->create(['vulnerability_type_id' => $rules->type($slug)->id, 'severity' => $rules->severity($slug),
        'url_terdampak' => 'http://localhost:8000', 'parameter' => $parameter, 'status' => Finding::OPEN]);
}

/**
 * A target page with no security headers, a cookie missing Secure/SameSite and a POST form without a token.
 */
function fakeWeakTarget(): void
{
    Http::fake(['localhost:8000*' => Http::response(
        '<form method="post" action="/login"><input name="email"></form>',
        200,
        ['Set-Cookie' => 'session=abc; HttpOnly'],
    )]);
}

it('queues a scan only for an authorized client on a verified target', function () {
    Bus::fake();
    $profile = webProfile();

    $client = scanClient();
    $scan = app(StartScan::class)->handle($client, scanTarget($client), $profile->id);

    expect($scan->status)->toBe(Scan::QUEUED);
    Bus::assertDispatched(RunScan::class, fn (RunScan $job) => $job->scanId === $scan->id);

    expect(fn () => app(StartScan::class)->handle($client, scanTarget($client, Target::PENDING), $profile->id))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(StartScan::class)->handle(User::factory()->create()->assignRole('client'), scanTarget(), $profile->id))
        ->toThrow(AuthorizationException::class);
});

it('refuses to queue a scan for a host that is not on the allowlist or is switched off', function () {
    Bus::fake();
    $client = scanClient();
    $unlisted = Target::factory()->for($client)->create(['base_url' => 'https://unlisted.test']);

    expect(fn () => app(StartScan::class)->handle($client, $unlisted, webProfile()->id))
        ->toThrow(ValidationException::class, 'belum ada di whitelist');

    AllowedHost::query()->where('host', 'localhost')->update(['is_active' => false]);

    expect(fn () => app(StartScan::class)->handle($client, scanTarget($client), webProfile()->id))
        ->toThrow(ValidationException::class, 'dinonaktifkan')
        ->and(Scan::query()->count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('rejects a test account of another target', function () {
    Bus::fake();
    $client = scanClient();
    $other = scanTarget($client);
    $account = $other->targetTestAccounts()->create(['label_role' => 'nasabah', 'username' => 'u', 'encrypted_password' => 'p']);

    expect(fn () => app(StartScan::class)->handle($client, scanTarget($client), webProfile()->id, $account->id))
        ->toThrow(ValidationException::class);
});

it('runs the profile tools, logs each call and turns the output into findings', function () {
    fakeWeakTarget();
    $client = scanClient();
    $scan = Scan::factory()->for(scanTarget($client))->for(webProfile())->create(['status' => Scan::QUEUED, 'progress' => 0]);

    (new RunScan($scan->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    $scan->refresh();
    $types = $scan->findings()->with('vulnerabilityType')->get()->map(fn (Finding $f) => $f->vulnerabilityType->kode_cwe.' '.$f->parameter);

    expect($scan->status)->toBe(Scan::COMPLETED)
        ->and($scan->progress)->toBe(100)
        ->and($scan->toolCalls()->count())->toBe(3)
        ->and($scan->toolCalls()->whereNull('chat_message_id')->count())->toBe(3)
        ->and($types)->toContain('CWE-693 Content-Security-Policy', 'CWE-1021 X-Frame-Options', 'CWE-614 session', 'CWE-1275 session', 'CWE-352 form #1 action="/login"')
        // HSTS is only raised for HTTPS targets, and the cookie already has HttpOnly.
        ->and($types->filter(fn ($t) => str_starts_with($t, 'CWE-319') || str_starts_with($t, 'CWE-1004')))->toBeEmpty();
});

it('stops a cancelled scan before running the next tool', function () {
    fakeWeakTarget();
    $scan = Scan::factory()->for(scanTarget())->for(webProfile())->create(['status' => Scan::QUEUED, 'progress' => 0]);
    $scan->update(['status' => Scan::CANCELLED]);

    (new RunScan($scan->id, $scan->target->user_id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    expect($scan->fresh()->status)->toBe(Scan::CANCELLED)->and($scan->toolCalls()->count())->toBe(0);
});

it('fails the scan when the target is no longer verified', function () {
    $client = scanClient();
    $scan = Scan::factory()->for(scanTarget($client, Target::REJECTED))->for(webProfile())->create(['status' => Scan::QUEUED]);

    (new RunScan($scan->id, $scan->target->user_id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    expect($scan->fresh()->status)->toBe(Scan::FAILED);
});

it('fails a queued scan when its host leaves the allowlist before the worker runs it', function () {
    Http::fake();
    $client = scanClient();
    $scan = Scan::factory()->for(scanTarget($client))->for(webProfile())->create(['status' => Scan::QUEUED]);
    AllowedHost::query()->where('host', 'localhost')->update(['is_active' => false]);

    (new RunScan($scan->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    expect($scan->fresh()->status)->toBe(Scan::FAILED);
    Http::assertNothingSent();
});

it('refuses queued scans whose profile or target is owned by another client', function () {
    Http::fake();
    $client = scanClient();
    $foreign = scanClient();
    $privateProfile = $foreign->scanProfiles()->create(['nama' => 'Profil pribadi', 'tipe' => 'quick']);

    foreach ([[scanTarget($client), $privateProfile], [scanTarget($foreign), webProfile()]] as [$target, $profile]) {
        $scan = Scan::factory()->for($target)->for($profile)->create(['status' => Scan::QUEUED]);

        (new RunScan($scan->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

        expect($scan->fresh()->status)->toBe(Scan::FAILED);
    }

    Http::assertNothingSent();
});

it('closes findings of the original scan that a re-test no longer finds', function () {
    Http::fake(['localhost:8000*' => Http::response('ok', 200, [
        'Content-Security-Policy' => "default-src 'self'", 'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer', 'Permissions-Policy' => 'camera=()',
    ])]);
    $rules = app(FindingRules::class);
    $profile = webProfile(['check_security_headers']);
    $client = scanClient();
    $original = Scan::factory()->for(scanTarget($client))->for($profile)->create();
    $csp = $original->findings()->create(['vulnerability_type_id' => $rules->type('missing-csp')->id, 'severity' => 'medium',
        'url_terdampak' => 'http://localhost:8000', 'parameter' => 'Content-Security-Policy', 'status' => Finding::CONFIRMED]);
    $frames = $original->findings()->create(['vulnerability_type_id' => $rules->type('missing-frame-options')->id, 'severity' => 'medium',
        'url_terdampak' => 'http://localhost:8000', 'parameter' => 'X-Frame-Options', 'status' => Finding::OPEN]);
    $retest = Scan::factory()->for($original->target)->for($profile)->create(['status' => Scan::QUEUED, 'retest_of_id' => $original->id]);

    (new RunScan($retest->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), $rules);

    expect($csp->fresh()->status)->toBe(Finding::FIXED)
        ->and($frames->fresh()->status)->toBe(Finding::OPEN);
});

it('keeps findings open when the target cannot be reached during the re-test', function () {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));
    $profile = webProfile(['check_security_headers']);
    $client = scanClient();
    $original = Scan::factory()->for(scanTarget($client))->for($profile)->create();
    $csp = scanEngineFinding($original, 'missing-csp', 'Content-Security-Policy');
    $retest = Scan::factory()->for($original->target)->for($profile)->create(['status' => Scan::QUEUED, 'retest_of_id' => $original->id]);

    (new RunScan($retest->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    expect($retest->fresh()->status)->toBe(Scan::COMPLETED)
        ->and($csp->fresh()->status)->toBe(Finding::OPEN);
});

it('closes only the findings of tools that ran during the re-test', function () {
    Http::fake(['localhost:8000*' => Http::response('ok', 200, [
        'Content-Security-Policy' => "default-src 'self'", 'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer', 'Permissions-Policy' => 'camera=()', 'X-Frame-Options' => 'DENY',
    ])]);
    Tool::factory()->create(['nama' => 'check_cookie_flags', 'status' => false]);
    $profile = webProfile(['check_security_headers', 'check_cookie_flags']);
    $client = scanClient();
    $original = Scan::factory()->for(scanTarget($client))->for($profile)->create();
    $csp = scanEngineFinding($original, 'missing-csp', 'Content-Security-Policy');
    $cookie = scanEngineFinding($original, 'cookie-without-secure', 'session');
    $retest = Scan::factory()->for($original->target)->for($profile)->create(['status' => Scan::QUEUED, 'retest_of_id' => $original->id]);

    (new RunScan($retest->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    expect($csp->fresh()->status)->toBe(Finding::FIXED)
        ->and($cookie->fresh()->status)->toBe(Finding::OPEN);
});

/**
 * @return array<string, string>
 */
function allSecurityHeaders(): array
{
    return [
        'Strict-Transport-Security' => 'max-age=63072000', 'Content-Security-Policy' => "default-src 'self'",
        'X-Frame-Options' => 'DENY', 'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer', 'Permissions-Policy' => 'camera=()',
    ];
}

it('issues the certificate by itself when a re-test finishes clean and every tool ran', function () {
    Http::fake(['localhost:8000*' => Http::response('ok', 200, allSecurityHeaders())]);
    $profile = webProfile(['check_security_headers']);
    $client = scanClient();
    $original = Scan::factory()->for(scanTarget($client))->for($profile)->create();
    $csp = scanEngineFinding($original, 'missing-csp', 'Content-Security-Policy');
    $retest = Scan::factory()->for($original->target)->for($profile)->create(['status' => Scan::QUEUED, 'retest_of_id' => $original->id]);

    (new RunScan($retest->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    expect($csp->fresh()->status)->toBe(Finding::FIXED)
        ->and($retest->certificate)->not->toBeNull()
        ->and($retest->certificate->nomor)->toBe(sprintf('CERT-%d-%05d', now()->year, $retest->id))
        ->and($client->can('view', $retest->certificate))->toBeTrue();
});

it('does not issue a certificate while the re-test still finds something', function () {
    Http::fake(['localhost:8000*' => Http::response('ok', 200, [])]);
    $profile = webProfile(['check_security_headers']);
    $client = scanClient();
    $original = Scan::factory()->for(scanTarget($client))->for($profile)->create();
    scanEngineFinding($original, 'missing-csp', 'Content-Security-Policy');
    $retest = Scan::factory()->for($original->target)->for($profile)->create(['status' => Scan::QUEUED, 'retest_of_id' => $original->id]);

    (new RunScan($retest->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    expect($retest->fresh()->status)->toBe(Scan::COMPLETED)
        ->and($retest->certificate()->exists())->toBeFalse();
});

it('does not issue a certificate when a tool could not check the target, even with no findings', function () {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));
    $profile = webProfile(['check_security_headers']);
    $client = scanClient();
    $original = Scan::factory()->for(scanTarget($client))->for($profile)->create();
    $retest = Scan::factory()->for($original->target)->for($profile)->create(['status' => Scan::QUEUED, 'retest_of_id' => $original->id]);

    (new RunScan($retest->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    expect($retest->fresh()->status)->toBe(Scan::COMPLETED)
        ->and($retest->certificate()->exists())->toBeFalse();
});

it('does not issue a certificate when one tool of the profile is disabled', function () {
    Http::fake(['localhost:8000*' => Http::response('ok', 200, allSecurityHeaders())]);
    Tool::factory()->create(['nama' => 'check_cookie_flags', 'status' => false]);
    $profile = webProfile(['check_security_headers', 'check_cookie_flags']);
    $client = scanClient();
    $original = Scan::factory()->for(scanTarget($client))->for($profile)->create();
    $retest = Scan::factory()->for($original->target)->for($profile)->create(['status' => Scan::QUEUED, 'retest_of_id' => $original->id]);

    (new RunScan($retest->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    expect($retest->certificate()->exists())->toBeFalse();
});

it('does not issue a certificate for a first scan', function () {
    Http::fake(['localhost:8000*' => Http::response('ok', 200, allSecurityHeaders())]);
    $client = scanClient();
    $scan = Scan::factory()->for(scanTarget($client))->for(webProfile(['check_security_headers']))->create(['status' => Scan::QUEUED]);

    (new RunScan($scan->id, $client->id))->handle(app(App\Services\Agent\ToolExecutor::class), app(App\Tools\ToolRegistry::class), app(FindingRules::class));

    expect($scan->fresh()->status)->toBe(Scan::COMPLETED)
        ->and($scan->certificate()->exists())->toBeFalse();
});

it('tells a real tool report from an answer that never checked the target', function () {
    $rules = app(FindingRules::class);

    expect($rules->checked("Security headers for https://x.test (HTTP 200):\nMissing:\n- X-Frame-Options (clickjacking)"))->toBeTrue()
        ->and($rules->checked('Could not connect to https://x.test: Connection refused'))->toBeFalse()
        ->and($rules->checked('Could not complete a TLS handshake with https://x.test: timeout'))->toBeFalse()
        ->and($rules->checked('Error: tool [check_tls] is disabled.'))->toBeFalse()
        ->and($rules->checked('Stopped at https://x.test: more than 5 redirects.'))->toBeFalse()
        ->and($rules->checked('Tidak bisa menjalankan nmap untuk x.test: not found. Pastikan nmap terpasang di mesin ini.'))->toBeFalse()
        ->and($rules->checked('nmap gagal untuk x.test (exit 1): boom'))->toBeFalse()
        ->and($rules->checked('https://x.test redirects to https://y.test, which is outside the scope of this target, so it was not requested.'))->toBeFalse();
});

it('saves each report version as an escaped HTML snapshot of the findings', function () {
    Storage::fake('local');
    $client = scanClient();
    $target = Target::factory()->for($client)->create(['nama' => "O'Conner Inc"]);
    $scan = Scan::factory()->for($target)->create(['status' => Scan::COMPLETED]);
    Finding::factory()->for($scan)->create(['url_terdampak' => 'http://localhost:8000/<script>']);

    $first = app(GenerateReport::class)->handle($client, $scan);
    $second = app(GenerateReport::class)->handle($client, $scan);

    expect([$first->versi, $second->versi])->toBe([1, 2]);
    Storage::disk('local')->assertExists($second->file_path);
    expect(Storage::disk('local')->get($second->file_path))
        ->toContain(e($scan->target->nama))
        ->not->toContain($scan->target->nama)
        ->toContain('&lt;script&gt;')
        ->not->toContain('http://localhost:8000/<script>');

    $running = Scan::factory()->for(scanTarget($client))->create(['status' => Scan::RUNNING]);
    expect(fn () => app(GenerateReport::class)->handle($client, $running))->toThrow(ValidationException::class);
});

it('adds the AI analysis of a report as a comment', function () {
    Storage::fake('local');
    config()->set('llm.base_url', 'https://llm.test/v1');
    Http::fake(['llm.test/*' => Http::response(['model' => 'qwen3:14b', 'choices' => [['message' => ['role' => 'assistant', 'content' => 'Perbaiki CSRF dulu.']]]])]);
    $client = scanClient();
    $scan = Scan::factory()->for(scanTarget($client))->create(['status' => Scan::COMPLETED]);
    $report = app(GenerateReport::class)->handle($client, $scan);

    $comment = app(AnalyzeReport::class)->handle($client, $report);

    expect($comment)->toBeInstanceOf(Comment::class)
        ->and($comment->user_id)->toBe($client->id)
        ->and($comment->isi)->toStartWith('Analisis AI (qwen3:14b)')->toContain('Perbaiki CSRF dulu.');
    Http::assertSent(fn ($request) => ! isset($request->data()['tools']));
});

it('reports a clear error when the AI is down', function () {
    Storage::fake('local');
    config()->set('llm.base_url', 'https://llm.test/v1');
    Http::fake(['llm.test/*' => Http::response('down', 504)]);
    $client = scanClient();
    $report = app(GenerateReport::class)->handle($client, Scan::factory()->for(scanTarget($client))->create(['status' => Scan::COMPLETED]));

    expect(fn () => app(AnalyzeReport::class)->handle($client, $report))->toThrow(ValidationException::class);
});
