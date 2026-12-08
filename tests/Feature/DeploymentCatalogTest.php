<?php

use App\Workflows\WorkflowDefinitions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\Services\SubsystemPool;

test('the editor loads selected remote schemas from the same release as its deployment', function () {
    $path = sys_get_temp_dir().'/ihub-catalog-'.Str::uuid().'.json';
    config([
        'deployment.enabled' => true,
        'deployment.operations' => ['telegram-send' => 'notifications'],
        'deployment.catalog_path' => $path,
    ]);
    try {
        $this->artisan('deployment:catalog', ['path' => $path])->assertSuccessful();
        expect(array_keys(File::json($path)))->toBe(['telegram-send']);
        $pool = Mockery::mock(SubsystemPool::class);
        $pool->shouldNotReceive('getAll');
        $definitions = new WorkflowDefinitions($pool);
        $catalog = $definitions->catalog();
        expect($catalog)->toHaveKeys(['start', 'telegram-send'])
            ->and($catalog['telegram-send']['options'])->toHaveKey('message_template')
            ->and($catalog)->not->toHaveKey('mapper')
            ->and(fn () => $definitions->graph(['node' => ['id' => 'node', 'subsystem' => 'mapper']]))->toThrow(ValidationException::class);

        config(['deployment.operations' => ['missing' => 'other']]);
        expect(fn () => $definitions->catalog())->toThrow(RuntimeException::class, 'missing');
    } finally {
        File::delete($path);
    }
});
