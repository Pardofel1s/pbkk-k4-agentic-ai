<?php

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Finding;
use App\Models\Scan;
use App\Models\Target;
use App\Models\TargetTestAccount;
use App\Models\ToolCall;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function chatWithToolCalls(User $user, int $messages): ChatSession
{
    $session = ChatSession::factory()->for($user)->create();

    ChatMessage::factory($messages)->for($session)->create()->each(
        fn (ChatMessage $message) => ToolCall::factory(2)->for($message)
            ->for(Finding::factory(), 'loggable')
            ->create()
    );

    return $session;
}

it('shows the chat history with a constant number of queries (no N+1)', function () {
    $user = User::factory()->create();

    $countQueries = function (ChatSession $session) use ($user): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user)->get(route('chat-sessions.show', $session))->assertOk();

        return count(DB::getQueryLog());
    };

    $small = chatWithToolCalls($user, 2);
    $countQueries($small); // warm-up: the first request also loads the Spatie permission cache

    expect($countQueries($small))
        ->toBe($countQueries(chatWithToolCalls($user, 10)));
});

it('forbids other clients from reading a chat session', function () {
    $session = chatWithToolCalls(User::factory()->create()->assignRole('client'), 1);

    $this->actingAs(User::factory()->create()->assignRole('client'))
        ->get(route('chat-sessions.show', $session))
        ->assertForbidden();
});

it('cascades deletes from a user down to messages and tool calls', function () {
    $user = User::factory()->create();
    chatWithToolCalls($user, 3);

    $user->delete();

    expect(ChatSession::count())->toBe(0)
        ->and(ChatMessage::count())->toBe(0)
        ->and(ToolCall::count())->toBe(0);
});

it('cascades deletes from a target down to scans and findings', function () {
    $target = Target::factory()->create();
    Finding::factory(2)->for(Scan::factory()->for($target))->create();

    $target->delete();

    expect(Scan::count())->toBe(0)
        ->and(Finding::count())->toBe(0);
});

it('links a retest to its original scan', function () {
    $original = Scan::factory()->create();
    $retest = Scan::factory()->for($original->target)->create(['retest_of_id' => $original->id]);

    expect($retest->retestOf->is($original))->toBeTrue()
        ->and($original->retests->pluck('id')->all())->toBe([$retest->id]);
});

it('stores test account passwords encrypted', function () {
    $account = TargetTestAccount::factory()->create(['encrypted_password' => 'rahasia123']);

    expect(DB::table('target_test_accounts')->value('encrypted_password'))->not->toBe('rahasia123')
        ->and($account->fresh()->encrypted_password)->toBe('rahasia123');
});

it('links one chat session to one target and multiple scans', function () {
    $user = User::factory()->create()->assignRole('client');
    $target = Target::factory()->for($user)->create(['status_verifikasi' => Target::VERIFIED]);
    $session = ChatSession::factory()->for($user)->create(['target_id' => $target->id]);

    $first = Scan::factory()->for($target)->create();
    $second = Scan::factory()->for($target)->create(['retest_of_id' => $first->id]);

    Scan::query()->whereIn('id', [$first->id, $second->id])->update(['chat_session_id' => $session->id]);

    $session->refresh()->load(['target', 'scans']);

    expect($session->target->is($target))->toBeTrue()
        ->and($session->scans->pluck('id')->all())->toBe([$first->id, $second->id]);
});
