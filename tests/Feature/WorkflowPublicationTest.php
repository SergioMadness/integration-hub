<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

function publicationPayload(string $value): array
{
    $nodes = ['answer' => ['id' => 'answer', 'subsystem' => 'default-values', '_process_options' => ['map' => ['answer' => $value]]]];

    return ['name' => $value, 'is_active' => 1, 'is_default' => 0, 'flow_data' => json_encode($nodes, JSON_THROW_ON_ERROR)];
}

test('drafts remain private to the editor until publication and each live run records its version', function () {
    $this->actingAs(User::factory()->create());
    $first = publicationPayload('First');
    $second = publicationPayload('Second');
    $this->post(route('flows.store'), $first + ['publication_action' => 'draft'])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $edit = route('flows.update', $flow->id);
    $run = route('flows.run', $flow->id);
    expect((int) $flow->published_version)->toBe(0)->and((bool) $flow->is_active)->toBeFalse();
    $this->postJson($run, ['input' => []])->assertConflict();
    $this->get(route('flows.edit', $flow->id))->assertOk()->assertSee('Сохранить черновик')->assertSee('Опубликовать');
    $this->put($edit, $first + ['publication_action' => 'publish', 'editor_revision' => 1])->assertSessionHasNoErrors();
    $token = $this->postJson(route('flows.webhook-token', $flow->id))->json('token');
    $draft = array_merge($second, ['is_active' => 0, 'is_default' => 1]);
    $this->put($edit, $draft)->assertSessionHasNoErrors();
    expect($flow->fresh()->name)->toBe('First')->and((bool) $flow->fresh()->is_active)->toBeTrue()
        ->and((bool) $flow->fresh()->is_default)->toBeFalse();
    $this->get(route('flows.edit', $flow->id))->assertViewHas('editing', fn ($data) => $data['name'] === 'Second' && ! $data['is_active']);
    $this->postJson(route('flows.preview'), ['nodes' => json_decode($draft['flow_data'], true), 'input' => []])->assertJsonPath('output.answer', 'Second');
    $this->postJson(route('flows.webhook', $flow->id), ['event' => 1], ['Authorization' => 'Bearer '.$token])
        ->assertOk()->assertJsonPath('output.answer', 'First');
    $this->put($edit, $second + ['publication_action' => 'publish', 'editor_revision' => 3])->assertSessionHasNoErrors();
    $this->postJson($run, ['input' => []])->assertJsonPath('output.answer', 'Second');
    $this->put($edit, publicationPayload('Unpublished'))->assertSessionHasNoErrors();
    $restore = route('flows.versions.restore', [$flow->id, 1]);
    $this->post($restore, ['editor_revision' => 4])->assertConflict();
    $this->post($restore, ['editor_revision' => 5])->assertRedirect(route('flows.versions', $flow->id));
    $this->postJson($run, ['input' => []])->assertJsonPath('output.answer', 'First');
    $this->get(route('flows.versions', $flow->id))->assertSee('Версия 3')->assertSee('Восстановлена из версии 1');
    $this->get(route('flows.edit', $flow->id))->assertViewHas('editing', fn ($data) => $data['name'] === 'Unpublished');
    $history = $this->getJson(route('flows.runs', $flow->id))->assertOk()->collect();
    expect($history->pluck('flow_version')->sort()->values()->all())->toBe([1, 2, 3]);
    $this->put($edit, $second + ['publication_action' => 'publish', 'editor_revision' => 5])->assertConflict();
    $this->actingAs(User::factory()->create());
    $this->get(route('flows.versions', $flow->id))->assertNotFound();
    $this->post($restore, ['editor_revision' => 6])->assertNotFound();
});

test('a linked call continues to use the original legacy flow until publication and can run it again after rollback', function () {
    $this->actingAs($owner = User::factory()->create());
    $first = publicationPayload('Legacy');
    $child = new Flow(['owner_id' => $owner->uuid, 'name' => 'Legacy', 'is_active' => true,
        'data' => json_decode($first['flow_data'], true)]);
    $child->incrementing = false;
    $child->save();
    $this->post(route('flows.store'), ['name' => 'Parent', 'is_active' => 1, 'flow_data' => json_encode([
        'call' => ['id' => 'call', 'subsystem' => 'run-workflow', '_process_options' => ['flow_id' => $child->id]],
    ])])->assertSessionHasNoErrors();
    $parent = Flow::where('name', 'Parent')->sole();
    $run = route('flows.run', $parent->id);
    $edit = route('flows.update', $child->id);
    $this->put($edit, publicationPayload('Changed'))->assertSessionHasNoErrors();
    $this->postJson($run, ['input' => []])->assertJsonPath('output.answer', 'Legacy');
    $this->put($edit, publicationPayload('Changed') + ['publication_action' => 'publish'])->assertSessionHasNoErrors();
    $this->postJson($run, ['input' => []])->assertJsonPath('output.answer', 'Changed');
    $this->post(route('flows.versions.restore', [$child->id, 1]), ['editor_revision' => 2])->assertSessionHasNoErrors();
    $this->postJson($run, ['input' => []])->assertJsonPath('output.answer', 'Legacy');
    expect(DB::table('workflow_runs')->where('flow_id', $child->id)->orderBy('flow_version')->pluck('flow_version')->all())->toBe([1, 2, 3]);
});
