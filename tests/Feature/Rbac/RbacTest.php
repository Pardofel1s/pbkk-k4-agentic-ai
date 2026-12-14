<?php

use App\Actions\CreateTarget;
use App\Models\AllowedHost;
use App\Models\Certificate;
use App\Models\ChatSession;
use App\Models\Comment;
use App\Models\Finding;
use App\Models\Report;
use App\Models\Scan;
use App\Models\Target;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolesAndAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function userWithRole(string $role): User
{
    return User::factory()->create()->assignRole($role);
}

function seededAdmin(): User
{
    return User::query()->firstWhere('email', config('auth.admin.email'));
}

function targetOf(User $owner, string $status = Target::VERIFIED): Target
{
    return Target::factory()->for($owner)->create(['status_verifikasi' => $status]);
}

function targetInput(array $overrides = []): array
{
    return [...['nama' => 'Portal 2.0', 'base_url' => 'https://staging.example.test', 'lingkungan' => 'staging'], ...$overrides];
}

describe('accounts', function () {
    it('seeds exactly one admin, idempotently', function () {
        $this->seed(RolesAndAdminSeeder::class);

        expect(User::role('admin')->count())->toBe(1)
            ->and(seededAdmin()->hasRole('admin'))->toBeTrue();
    });

    it('runs the full development seeder (WithoutModelEvents) on an empty database', function () {
        // Same state as `migrate:fresh --seed`: no roles or permissions yet.
        Role::query()->delete();
        Permission::query()->delete();

        $this->seed(DatabaseSeeder::class);

        $client = User::query()->firstWhere('email', 'client@example.com');

        expect(Role::query()->orderBy('name')->pluck('name')->all())->toBe(['admin', 'client'])
            ->and($client->can('profiles.create'))->toBeTrue()
            ->and($client->can('scans.run'))->toBeTrue()
            ->and($client->can('chat.use'))->toBeTrue()
            ->and($client->can('targets.view-any'))->toBeFalse();
    });

    it('refuses to create the admin without ADMIN_PASSWORD', function () {
        seededAdmin()->delete();
        config(['auth.admin.password' => null]);

        $this->seed(RolesAndAdminSeeder::class);
    })->throws(RuntimeException::class, 'ADMIN_PASSWORD');

    it('registers public sign-ups as clients only', function () {
        Volt::test('pages.auth.register')
            ->set('name', 'Client')
            ->set('email', 'client@example.com')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('register');

        expect(User::query()->firstWhere('email', 'client@example.com')->getRoleNames()->all())->toBe(['client']);
    });

    it('takes chat.view-any back from an admin role that still has it', function () {
        Role::findByName('admin', 'web')->givePermissionTo(Permission::findOrCreate('chat.view-any', 'web'));
        expect(seededAdmin()->can('chat.view-any'))->toBeTrue();

        $this->seed(RolesAndAdminSeeder::class);

        expect(seededAdmin()->fresh()->can('chat.view-any'))->toBeFalse();
    });

    it('moves former analysts to client on repeated seeds and preserves the account and its records', function () {
        $legacy = Role::findOrCreate('analyst', 'web');
        $legacy->givePermissionTo('scans.run', 'chat.use', 'targets.view-any');
        $user = User::factory()->create()->assignRole($legacy);
        $target = targetOf($user);

        $this->seed(RolesAndAdminSeeder::class);
        $this->seed(RolesAndAdminSeeder::class);

        $user->refresh();
        expect($user->getRoleNames()->all())->toBe(['client'])
            ->and($user->ownsTarget($target->id))->toBeTrue()
            ->and($user->can('targets.view-any'))->toBeFalse()
            ->and($user->can('scans.run'))->toBeTrue()
            ->and($user->can('chat.use'))->toBeTrue()
            ->and(Role::query()->orderBy('name')->pluck('name')->all())->toBe(['admin', 'client']);
    });

    it('never lets the admin delete their own account', function () {
        expect(seededAdmin()->can('delete', seededAdmin()))->toBeFalse()
            ->and(seededAdmin()->can('delete', userWithRole('client')))->toBeTrue()
            ->and(userWithRole('client')->can('delete', userWithRole('client')))->toBeFalse();
    });
});

describe('targets', function () {
    it('creates verified targets for clients and admins when the host is allowed', function () {
        AllowedHost::factory()->create(['host' => 'staging.example.test']);

        expect(app(CreateTarget::class)->handle(userWithRole('client'), targetInput())->status_verifikasi)->toBe(Target::VERIFIED)
            ->and(app(CreateTarget::class)->handle(seededAdmin(), targetInput())->status_verifikasi)->toBe(Target::VERIFIED);
    });

    it('refuses a target whose host is not on the allowlist or is switched off', function () {
        $client = userWithRole('client');

        expect(fn () => app(CreateTarget::class)->handle($client, targetInput()))
            ->toThrow(ValidationException::class, 'belum ada di whitelist');

        AllowedHost::factory()->create(['host' => 'staging.example.test', 'is_active' => false]);

        expect(fn () => app(CreateTarget::class)->handle($client, targetInput()))
            ->toThrow(ValidationException::class, 'dinonaktifkan')
            ->and(Target::query()->count())->toBe(0);
    });

    it('does not let accounts without permission create targets', function () {
        app(CreateTarget::class)->handle(User::factory()->create(), targetInput());
    })->throws(AuthorizationException::class);

    it('rejects production targets', function () {
        app(CreateTarget::class)->handle(userWithRole('client'), targetInput(['lingkungan' => 'production']));
    })->throws(ValidationException::class);

    it('cannot be self-verified through mass assignment', function () {
        $target = targetOf(userWithRole('client'), Target::PENDING);

        $target->update(['status_verifikasi' => Target::VERIFIED]);

        expect($target->fresh()->status_verifikasi)->toBe(Target::PENDING);
    });

    it('marks targets still waiting for verification as verified when the seeder runs', function () {
        $client = userWithRole('client');
        $pending = targetOf($client, Target::PENDING);
        $rejected = targetOf($client, Target::REJECTED);

        $this->seed(RolesAndAdminSeeder::class);
        $this->seed(RolesAndAdminSeeder::class);

        expect($pending->fresh()->status_verifikasi)->toBe(Target::VERIFIED)
            ->and($rejected->fresh()->status_verifikasi)->toBe(Target::REJECTED);
    });

    it('lets owners edit and delete their own targets, verified or not, but never another client\'s', function () {
        $client = userWithRole('client');
        $other = userWithRole('client');

        expect($client->can('update', targetOf($client, Target::PENDING)))->toBeTrue()
            ->and($client->can('delete', targetOf($client, Target::REJECTED)))->toBeTrue()
            ->and($client->can('update', targetOf($client)))->toBeTrue()
            ->and($client->can('delete', targetOf($client)))->toBeTrue()
            ->and($client->can('update', targetOf($other)))->toBeFalse()
            ->and($client->can('delete', targetOf($other)))->toBeFalse()
            ->and(seededAdmin()->can('update', targetOf($client)))->toBeTrue();
    });

    it('lists only their own targets for clients', function () {
        $client = userWithRole('client');
        targetOf($client);
        targetOf(userWithRole('client'));

        expect(Target::visibleTo($client)->count())->toBe(1)
            ->and(Target::visibleTo(seededAdmin())->count())->toBe(2);
    });
});

describe('testing results', function () {
    it('requires both scan permission and ownership of a verified target', function () {
        $operator = userWithRole('client');
        $client = userWithRole('client');
        $foreignScan = Scan::factory()->for(targetOf($client))->create();

        expect($operator->can('create', [Scan::class, targetOf($operator)]))->toBeTrue()
            ->and($operator->can('create', [Scan::class, targetOf($operator, Target::PENDING)]))->toBeFalse()
            ->and($operator->can('create', [Scan::class, targetOf($client)]))->toBeFalse()
            ->and($operator->can('update', $foreignScan))->toBeFalse()
            ->and(seededAdmin()->can('create', [Scan::class, targetOf($client)]))->toBeFalse();
    });

    it('allows clients to review and generate only their own results', function () {
        $client = userWithRole('client');
        $own = Scan::factory()->for(targetOf($client))->create();
        $other = Scan::factory()->create();

        expect($client->can('view', $own))->toBeTrue()
            ->and($client->can('view', $other))->toBeFalse()
            ->and($client->can('view', Finding::factory()->for($own)->create()))->toBeTrue()
            ->and($client->can('view', Finding::factory()->for($other)->create()))->toBeFalse()
            ->and($client->can('update', Finding::factory()->for($own)->create()))->toBeTrue()
            ->and($client->can('update', Finding::factory()->for($other)->create()))->toBeFalse()
            ->and($client->can('create', [Report::class, $own]))->toBeTrue()
            ->and($client->can('create', [Report::class, $other]))->toBeFalse()
            ->and($client->can('view', Report::factory()->for($own)->create()))->toBeTrue()
            ->and($client->can('view', Report::factory()->for($other)->create()))->toBeFalse()
            ->and($client->can('view', Certificate::factory()->for($own)->create()))->toBeTrue()
            ->and($client->can('view', Certificate::factory()->for($other)->create()))->toBeFalse();
    });

    it('keeps chat sessions private to their owner, admins included', function () {
        $owner = userWithRole('client');
        $session = ChatSession::factory()->for($owner)->create();

        expect(userWithRole('client')->can('view', $session))->toBeFalse()
            ->and($owner->can('view', $session))->toBeTrue()
            ->and(seededAdmin()->can('view', $session))->toBeFalse()
            ->and(seededAdmin()->can('chat.view-any'))->toBeFalse()
            ->and(seededAdmin()->can('update', $session))->toBeFalse()
            ->and(seededAdmin()->can('create', ChatSession::class))->toBeFalse();
    });
});

describe('comments', function () {
    it('lets clients comment only on their own findings and reports', function () {
        $client = userWithRole('client');
        $scan = Scan::factory()->for(targetOf($client))->create();
        $finding = Finding::factory()->for($scan)->create();

        expect($client->can('create', [Comment::class, $finding]))->toBeTrue()
            ->and($client->can('create', [Comment::class, Report::factory()->for($scan)->create()]))->toBeTrue()
            ->and($client->can('create', [Comment::class, Finding::factory()->create()]))->toBeFalse()
            ->and($client->can('create', [Comment::class, $scan]))->toBeFalse()
            ->and(userWithRole('client')->can('create', [Comment::class, $finding]))->toBeFalse()
            ->and(seededAdmin()->can('create', [Comment::class, $finding]))->toBeFalse();
    });

    it('lets only the author delete a comment', function () {
        $comment = Comment::factory()->for(userWithRole('client'))->create();

        expect($comment->user->can('delete', $comment))->toBeTrue()
            ->and(userWithRole('client')->can('delete', $comment))->toBeFalse();
    });

    it('removes comments of findings and reports deleted through a cascade', function () {
        $target = targetOf(userWithRole('client'));
        $scan = Scan::factory()->for($target)->create();
        Comment::factory()->for(Finding::factory()->for($scan)->create(), 'commentable')->create();
        Comment::factory()->for(Report::factory()->for($scan)->create(), 'commentable')->create();
        $unrelated = Comment::factory()->create();

        $target->delete();

        expect(Comment::query()->pluck('id')->all())->toBe([$unrelated->id]);
    });
});
