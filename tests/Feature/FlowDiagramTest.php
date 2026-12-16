<?php

use App\Models\User;
use App\Workflows\WorkflowPublications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

test('an iteration can create a child draft and edit its graph without publishing or overwriting another editor', function () {
    $this->actingAs($owner = User::factory()->create());
    $draft = $this->postJson(route('flows.diagram.store'), ['name' => 'File', 'iteration' => true])
        ->assertOk()->assertJsonPath('has_draft', true)->assertJsonPath('is_active', false)
        ->assertJsonPath('published_version', 0)->assertJsonPath('editor_revision', 1)->json();
    expect(json_decode($draft['nodes']['start']['_ui']['inputTemplate'], true))->toBe(['item' => '', 'index' => 0]);
    $child = Flow::where('owner_id', $owner->uuid)->sole();
    $url = route('flows.diagram.show', $child->id);
    $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson($draft);
    $nodes = $draft['nodes'];
    $nodes['start']['next'] = ['upload'];
    $nodes['upload'] = ['id' => 'upload', 'subsystem' => 'jira-attach-files', '_mapping' => ['original.item' => 'files.0']];
    $change = ['flow_data' => json_encode($nodes), 'editor_revision' => 1, 'is_active' => true, 'name' => 'Other', 'publication_action' => 'publish'];
    $this->putJson($url, $change)->assertOk()->assertJsonPath('editor_revision', 2)->assertJsonPath('name', 'File')
        ->assertJsonPath('nodes.upload.prev.0', 'start')->assertJsonPath('published_version', 0)->assertJsonPath('is_active', false);
    $this->putJson($url, $change)->assertConflict();
    $this->putJson($url, ['flow_data' => '{}', 'editor_revision' => 2])->assertJsonValidationErrors('flow_data');
    $this->putJson($url, ['flow_data' => json_encode($nodes)])->assertJsonValidationErrors('editor_revision');
    $this->getJson($url)->assertJsonPath('editor_revision', 2);
    $this->actingAs(User::factory()->create());
    $this->getJson($url)->assertNotFound();
    $this->putJson($url, $change)->assertNotFound();
});

test('editing a linked graph preserves draft settings and the active publication and rejects self references', function () {
    $this->actingAs(User::factory()->create());
    $nodes = ['start' => ['id' => 'start', 'subsystem' => 'start']];
    $this->post(route('flows.store'), ['name' => 'Live', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $publications = app(WorkflowPublications::class);
    $live = $publications->editing($flow);
    $settings = ['name' => 'Draft', 'is_active' => false, 'is_default' => false, 'schedule_cron' => '0 12 * * *', 'schedule_timezone' => 'UTC'];
    $publications->save($flow, $nodes, $settings, false, 1);
    $url = route('flows.diagram.show', $flow->id);
    $nodes['start']['_ui'] = ['x' => 100, 'y' => 20, 'label' => 'Changed'];
    $this->putJson($url, ['editor_revision' => 2, 'flow_data' => json_encode($nodes)])->assertOk()
        ->assertJsonPath('nodes.start._ui.label', 'Changed')->assertJsonPath('published_version', 1);
    expect($publications->editing($flow->refresh()))->toMatchArray($settings)
        ->and($publications->editing($flow, 1))->toBe($live);
    $recursive = ['call' => ['id' => 'call', 'subsystem' => 'run-workflow', '_process_options' => ['flow_id' => $flow->id]]];
    $this->putJson($url, ['editor_revision' => 3, 'flow_data' => json_encode($recursive)])->assertJsonValidationErrors('flow_data');
});
