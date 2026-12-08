<?php

use Symfony\Component\Process\Process;

function loadBufferConfig(array $environment = []): Process
{
    $process = new Process([PHP_BINARY, '-r', "require 'vendor/autoload.php'; echo json_encode(require 'config/buffer.php', JSON_THROW_ON_ERROR);"], base_path(), $environment + [
        'IHUB_DEPLOYMENT' => 'true', 'IHUB_BUFFER_BITRIX_ENABLED' => false, 'IHUB_BUFFER_MANAGER_IDS' => false,
        'IHUB_BUFFER_BITRIX_URL' => false, 'IHUB_BUFFER_BITRIX_HOOK' => false, 'IHUB_BUFFER_INTERVAL' => false,
    ]);
    $process->run();

    return $process;
}

test('a Docker buffer accepts events immediately and has no external endpoint by default', function () {
    expect(json_decode(loadBufferConfig()->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'capacity_checks' => false, 'managers' => [], 'interval' => '', 'bitrix' => ['url' => '', 'hook' => ''],
    ]);
});

test('a Docker buffer uses the operator’s explicit capacity settings', function () {
    $config = loadBufferConfig([
        'IHUB_BUFFER_BITRIX_ENABLED' => 'true', 'IHUB_BUFFER_INTERVAL' => '09:30-17:00',
        'IHUB_BUFFER_MANAGER_IDS' => '4, 7', 'IHUB_BUFFER_BITRIX_URL' => 'crm.example.test', 'IHUB_BUFFER_BITRIX_HOOK' => 'test',
    ]);
    expect(json_decode($config->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'capacity_checks' => true, 'managers' => [4, 7], 'interval' => '09:30-17:00', 'bitrix' => ['url' => 'crm.example.test', 'hook' => 'test'],
    ]);
    $missing = loadBufferConfig(['IHUB_BUFFER_BITRIX_ENABLED' => 'true']);
    expect($missing->isSuccessful())->toBeFalse()
        ->and($missing->getOutput().$missing->getErrorOutput())->toContain('IHUB_BUFFER_MANAGER_IDS');
});
