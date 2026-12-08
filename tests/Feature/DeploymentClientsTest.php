<?php

use CBS\IntegrationHub\IntegrationHubLMS\Services\LMSService;
use cbs\IntegrationHub\Paycloud\Services\PaycloudSubsystem;
use Composer\Autoload\ClassLoader;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request as EventData;
use professionalweb\IntegrationHub\Sendsay\Services\SendDataSubsystem;
use professionalweb\payment\drivers\paycloud\PaycloudProtocol;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->modules = new ClassLoader;
    foreach (['lms', 'sendsay', 'paycloud'] as $name) {
        $path = base_path('../integration-hub-'.$name);
        if (is_file($path.'/composer.json')) {
            $manifest = json_decode(file_get_contents($path.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
            foreach ($manifest['autoload']['psr-4'] as $prefix => $dir) {
                $this->modules->addPsr4($prefix, $path.'/'.$dir);
            }
        }
    }
    if ($vendor = getenv('IHUB_TEST_DEPLOYMENT_VENDOR')) {
        $this->modules->addPsr4('professionalweb\\payment\\', $vendor.'/professionalweb/payment-laravel-paycloud/src');
        $this->modules->addPsr4('professionalweb\\Paycloud\\', $vendor.'/professionalweb/paymentgate-lib/src');
    }
    $this->modules->register();
});

afterEach(function () {
    $this->modules->unregister();
});

test('LMS signs the original B2B forms for registration, lookup and access grants', function () {
    if (! class_exists(LMSService::class)) {
        $this->markTestSkipped('The LMS module checkout or installation is required.');
    }
    Http::preventStrayRequests();
    Http::fakeSequence()
        ->push(['id' => 51])
        ->push(['id' => 51, 'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'user@example.test'])
        ->push([])
        ->push([['message' => 'User not found']], 404);
    $client = (new LMSService)->setSettings(['url' => 'https://lms.example.test', 'secretKey' => 'secret', 'clientId' => 'client']);
    expect($client->register('user@example.test', 'Ada'))->toBe(51)
        ->and($client->getUser('user@example.test'))->toMatchArray(['id' => 51, 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $client->giveAccess(51, 'onboarding');

    foreach ([
        '/users' => ['email' => 'user@example.test', 'first_name' => 'Ada', 'last_name' => '', 'password' => ''],
        '/users/search' => ['idOrEmail' => 'user@example.test'],
        '/users/51/processes' => ['process_id' => 'onboarding', 'user' => 51],
    ] as $path => $fields) {
        $fields['signature'] = md5(http_build_query($fields).'secret');
        $fields['client_id'] = 'client';
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === 'https://lms.example.test/api/v1/b2b'.$path && $r->data() == $fields);
    }
    Http::assertSentCount(3);
    expect(fn () => $client->getUser('missing'))->toThrow(DomainException::class, 'User not found');
    $client->setSettings(['url' => 'https://other.example.test']);
    expect(fn () => $client->register('second@example.test', 'Second'))->toThrow(DomainException::class);
});

test('SendSay forwards questionnaire fields to member.set and follows its region redirect', function () {
    if (! class_exists(SendDataSubsystem::class)) {
        $this->markTestSkipped('The SendSay module checkout or installation is required.');
    }
    Http::preventStrayRequests();
    Http::fakeSequence()->push(['REDIRECT' => '/general/api/v100/json/'])->push(['request.id' => 'done'])
        ->push(['errors' => [['explain' => ['Form unavailable', 'Check settings']]]])
        ->push(['errors' => [['id' => 'error.auth']]], 403);
    $subsystem = (new SendDataSubsystem)->setProcessOptions(new ProcessOptions(['options' => ['api-key' => 'example-key']]));
    $data = ['email' => 'user@example.test', 'anketaId' => 'forms', 'fields' => ['q1' => 'answer']];
    expect($subsystem->process(new EventData(['body' => $data]))->getData())->toBe($data);
    foreach (['https://api.sendsay.ru/', 'https://api.sendsay.ru/general/api/v100/json/'] as $url) {
        Http::assertSent(function (Request $request) use ($url) {
            $body = json_decode($request['request'], true, flags: JSON_THROW_ON_ERROR);

            return $request->url() === $url && $request['apiversion'] === '100'
                && $body['action'] === 'member.set' && $body['apikey'] === 'example-key'
                && $body['email'] === 'user@example.test' && $body['obj'] === ['forms' => ['q1' => 'answer']];
        });
    }
    Http::assertSentCount(2);
    expect(fn () => $subsystem->process(new EventData(['body' => $data])))
        ->toThrow(DomainException::class, 'Form unavailable, Check settings');
    expect(fn () => $subsystem->process(new EventData(['body' => $data])))
        ->toThrow(DomainException::class, 'error.auth');
});

test('PayCloud sends the complete signed payment form via the configured driver', function () {
    if (! class_exists(PaycloudProtocol::class) || ! class_exists(PaycloudSubsystem::class)) {
        $this->markTestSkipped('Set IHUB_TEST_DEPLOYMENT_VENDOR to the vendor directory of an installation containing paycloud.');
    }
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = new Process([PHP_BINARY, '-S', $address, base_path('tests/Fixtures/paycloud-echo.php')]);
    $server->start();
    try {
        $server->waitUntil(fn ($type, $output) => str_contains($output, 'started'));
        $module = (new PaycloudSubsystem)->setProcessOptions(new ProcessOptions(['options' => [
            'url' => 'http://'.$address, 'token' => 'test-client', 'secret' => 'test-secret',
        ]]));
        $input = [
            'currency' => 'RUB', 'amount' => 11.5, 'email' => 'user@example.test', 'order_id' => '123',
            'products' => [['name' => 'Book', 'price' => 11.5]], 'extra_params' => ['origin' => 'workflow'],
            'return_url' => 'https://shop.example.test/return', 'locale' => 'en', 'ip' => '192.0.2.1',
        ];
        $result = $module->process(new EventData(['body' => $input]))->getData();
        [$path, $form] = json_decode($result['payment_link'], true, flags: JSON_THROW_ON_ERROR);
        expect($path)->toBe('/api/v1/payment')
            ->and($form)->toMatchArray([
                'currency' => 'RUR', 'order_id' => '123', 'amount' => '11.5', 'client_id' => 'test-client',
                'email' => $input['email'], 'ip' => $input['ip'], 'locale' => 'en', 'return_url' => $input['return_url'],
                'products' => [['name' => 'Book', 'price' => '11.5']], 'extra_params' => $input['extra_params'],
            ]);
        $signature = $form['signature'];
        unset($form['signature']);
        ksort($form, SORT_STRING);
        expect($signature)->toBe(md5(http_build_query($form).'test-secret'));
        $input['order_id'] = 'rejected';
        expect($module->process(new EventData(['body' => $input]))->getData()['payment_link'])->toBe('Payment rejected');
    } finally {
        $server->stop();
    }
});
