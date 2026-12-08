<?php

use App\Events\ApprovalRequested;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use App\Models\Group;
use App\Models\Policy;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function requestPayload(array $overrides = []): array
{
    return [
        'uuid' => (string) Str::uuid(),
        'username' => 'maria',
        'path' => '/Users/maria/Downloads/Figma.app/Contents/MacOS/Figma',
        'sha256' => str_repeat('cd', 32),
        'publisher' => 'Figma, Inc. (T8RA8NE3B7)',
        'reason' => 'Need it for the brand review',
        ...$overrides,
    ];
}

it('files a request, turns on fast polling and notifies approvers', function () {
    Event::fake([ApprovalRequested::class]);
    $computer = Computer::factory()->create();

    agentCall($computer, 'POST', route('agent.requests.store'), requestPayload())
        ->assertCreated()->assertJson(['status' => 'pending']);

    $request = ApprovalRequest::sole();
    expect($request->file_name)->toBe('Figma')
        ->and($computer->fresh()->fast_poll_until)->toBeGreaterThan(now());
    Event::assertDispatched(ApprovalRequested::class);
});

it('merges repeat requests for the same file', function () {
    $computer = Computer::factory()->create();

    $first = agentCall($computer, 'POST', route('agent.requests.store'), requestPayload())->json('id');
    agentCall($computer, 'POST', route('agent.requests.store'), requestPayload())->assertOk()->assertJson(['id' => $first]);

    expect(ApprovalRequest::count())->toBe(1);
});

it('parses Windows paths for the file name', function () {
    agentCall(Computer::factory()->create(), 'POST', route('agent.requests.store'), requestPayload(['path' => 'C:\\Users\\maria\\Downloads\\Setup.exe']));

    expect(ApprovalRequest::sole()->file_name)->toBe('Setup.exe');
});

it('shows only the computer\'s own requests', function () {
    $mine = ApprovalRequest::factory()->create();
    $theirs = ApprovalRequest::factory()->create();

    agentCall($mine->computer, 'GET', route('agent.requests.show', $mine->uuid))->assertOk()->assertJson(['id' => $mine->uuid]);
    agentCall($mine->computer, 'GET', route('agent.requests.show', $theirs->uuid))->assertNotFound();
});

it('auto-approves catalog apps for groups that opt in', function () {
    Event::fake([ApprovalRequested::class]);
    $group = Group::factory()->create(['auto_approve_catalog' => true]);
    $computer = Computer::factory()->for($group)->create();

    agentCall($computer, 'POST', route('agent.requests.store'), requestPayload(['publisher' => 'Slack Technologies, Inc. (BQR82RBBHL)']))
        ->assertCreated()
        ->assertJson(['status' => 'approved']);

    $policy = Policy::sole();
    expect($policy->value)->toBe('BQR82RBBHL')
        ->and($policy->group_id)->toBe($group->id)
        ->and(ApprovalRequest::sole()->decision_note)->toContain('Slack');
    Event::assertNotDispatched(ApprovalRequested::class);
});

it('escalates unknown publishers and flagged files even when auto-approval is on', function () {
    Event::fake([ApprovalRequested::class]);
    config(['gatekin.virustotal_key' => 'k']);
    Http::fake(['*' => Http::response(['data' => ['attributes' => ['last_analysis_stats' => ['malicious' => 3]]]])]);
    $computer = Computer::factory()->for(Group::factory()->create(['auto_approve_catalog' => true]))->create();

    agentCall($computer, 'POST', route('agent.requests.store'), requestPayload(['publisher' => 'Unknown Corp']))->assertJson(['status' => 'pending']);
    agentCall($computer, 'POST', route('agent.requests.store'), requestPayload(['uuid' => (string) Str::uuid(), 'sha256' => str_repeat('ef', 32), 'publisher' => 'Slack Technologies, Inc. (BQR82RBBHL)']))->assertJson(['status' => 'pending']);

    expect(Policy::count())->toBe(0);
    Event::assertDispatchedTimes(ApprovalRequested::class, 2);
});

it('leaves catalog apps to IT when the group has not opted in', function () {
    agentCall(Computer::factory()->create(), 'POST', route('agent.requests.store'), requestPayload(['publisher' => 'Slack Technologies, Inc. (BQR82RBBHL)']))
        ->assertJson(['status' => 'pending']);
});
