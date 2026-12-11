<?php

use App\Workflows\WorkflowDefinitions;
use App\Workflows\WorkflowModule;
use CBS\IntegrationHub\IntegrationHubLMS\Services\LMSService;
use cbs\IntegrationHub\Paycloud\Services\PaycloudSubsystem;
use Composer\Autoload\ClassLoader;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request as EventData;
use professionalweb\IntegrationHub\Sendsay\Providers\SendsayProvider;
use professionalweb\IntegrationHub\Sendsay\SendsayOperation;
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

describe('Sendsay automation', function () {
    beforeEach(function () {
        if (! enum_exists(SendsayOperation::class)) {
            $this->markTestSkipped('The Sendsay module checkout or installation is required.');
        }
        Http::preventStrayRequests();
        app()->register(SendsayProvider::class);
        $this->settings = ['account' => 'test_account', 'apikey' => 'sample+/='];
        $this->runStep = fn (string $operation, array $input, array $settings = []): array => app(WorkflowModule::class)->execute(
            new ProcessOptions(['subsystem_id' => 'sendsay-'.$operation, 'options' => $settings + $this->settings]), $input);
    });

    test('registers every operation for the editor and deployment worker', function () {
        $definitions = app(WorkflowDefinitions::class);
        $catalog = $definitions->installedOperations();
        $templates = $definitions->templateCatalog();
        $deployment = json_decode(file_get_contents(base_path('scripts/deployment_catalog.json')), true, flags: JSON_THROW_ON_ERROR);
        expect($deployment['sendsay']['operations'])->toBe(array_column(SendsayOperation::cases(), 'value'));
        foreach ($deployment['sendsay']['operations'] as $id) {
            expect($catalog[$id]['options']['apikey']['type'])->toBe('password')
                ->and($catalog[$id]['available_fields'])->not->toBeEmpty()
                ->and($catalog[$id]['out_fields'])->not->toBeEmpty()
                ->and($templates[$id]['options'])->not->toHaveKey('apikey');
        }
    });

    test('posts account JSON with the configured key and returns questionnaire results and warnings', function () {
        Http::fakeSequence()->push('', 307, ['Location' => '/region/api/v100/json/test_account'])
            ->push(['newbie' => 0, 'warnings' => [['id' => 'notice']]]);
        $input = ['email' => 'user@example.test', 'anketaId' => 'base', 'fields' => ['city' => null],
            'newbie_confirm' => 0, 'return_fresh_obj' => 1, 'account' => 'ignored', 'apikey' => 'ignored', 'action' => 'ignored'];
        $result = ($this->runStep)('send-data', $input);
        expect($result['fields'])->toBe(['city' => null])
            ->and($result['sendsay'])->toBe(['newbie' => 0, 'warnings' => [['id' => 'notice']]]);
        Http::assertSentCount(2);
        foreach (Http::recorded() as $i => [$request]) {
            expect($request->method())->toBe('POST')
                ->and($request->url())->toBe('https://api.sendsay.ru/'.($i === 0 ? 'general' : 'region').'/api/v100/json/test_account')
                ->and($request->hasHeader('Content-Type', 'application/json'))->toBeTrue()
                ->and($request->hasHeader('Authorization', 'sendsay apikey=sample%2B%2F%3D'))->toBeTrue()
                ->and(json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR))->toEqual(['action' => 'member.set', 'email' => $input['email'], 'return_fresh_obj' => 1,
                    'newbie.confirm' => 0, 'obj' => ['base' => ['city' => null]]]);
        }
    });

    test('builds the documented request for each workflow action', function (string $op, array $input, array $expected, array $reply, array $output) {
        Http::fakeSequence()->push($reply);
        $result = ($this->runStep)($op, $input);
        expect($result)->toMatchArray($output);
        Http::assertSentCount(1);
        expect(json_decode(Http::recorded()[0][0]->body(), true, flags: JSON_THROW_ON_ERROR))->toEqual($expected);
    })->with([
        'data keys' => ['send-data', ['email' => '42', 'addr_type' => 'id', 'datakey' => [['count', 'set', 0]]],
            ['action' => 'member.set', 'email' => '42', 'addr_type' => 'id', 'datakey' => [['count', 'set', 0]]],
            ['newbie' => '1'], ['sendsay' => ['newbie' => '1']]],
        'read a single key' => ['get-member', ['email' => 'x@y.test', 'datakey' => 'base.city'],
            ['action' => 'member.get', 'email' => 'x@y.test', 'datakey' => 'base.city'], ['datakey' => null], ['datakey' => null]],
        'absent member' => ['member-exists', ['email' => 'A@B.TEST'], ['action' => 'member.exists', 'email' => 'A@B.TEST'],
            ['list' => ['a@b.test' => '0']], ['exists' => false]],
        'invalid identifier' => ['member-exists', ['email' => '?'], ['action' => 'member.exists', 'email' => '?'],
            ['list' => ['?' => null]], ['exists' => null]],
        'join a list' => ['add-to-group', ['email' => 'x@y.test', 'group' => 'p12'],
            ['action' => 'member.set', 'email' => 'x@y.test', 'obj' => ['-group' => ['p12' => 1]]], ['newbie' => 1], ['newbie' => 1]],
        'leave a list' => ['remove-from-group', ['email' => 'x@y.test', 'group' => 'p12'],
            ['action' => 'member.set', 'email' => 'x@y.test', 'obj' => ['-group' => ['p12' => 0]], 'if_exists' => 'must'],
            ['newbie' => 0], ['newbie' => 0]],
        'import' => ['import-members', ['users_url' => 'rfs://upload/contacts.csv', 'request_id' => 'import-1', 'sequence_event' => 0],
            ['action' => 'member.import', 'users.url' => 'rfs://upload/contacts.csv', 'request.id' => 'import-1', 'sequence.event' => 0],
            ['track.id' => 23], ['track_id' => 23]],
        'personal letter' => ['send-issue', ['email' => 'x@y.test', 'group' => 'personal', 'draft_id' => 12, 'extra' => ['name' => 'Анна']],
            ['action' => 'issue.send', 'group' => 'personal', 'sendwhen' => 'now', 'email' => 'x@y.test', 'letter' => ['draft.id' => 12],
                'extra' => ['name' => 'Анна']], ['track.id' => 31], ['track_id' => 31]],
        'personal letter with recipient data' => ['send-issue', ['group' => 'personal', 'users_list' => [['member' => ['email' => 'x@y.test']]],
            'letter' => ['draft.id' => 12], 'customer_id' => 'c9'],
            ['action' => 'issue.send', 'group' => 'personal', 'sendwhen' => 'now', 'letter' => ['draft.id' => 12],
                'users.list' => [['member' => ['email' => 'x@y.test']]], 'customer.id' => 'c9'], ['track.id' => 32], ['track_id' => 32]],
        'express campaign' => ['send-issue', ['group' => 'masssending', 'users_url' => 'rfs://upload/offer.csv', 'draft_id' => 'offer'],
            ['action' => 'issue.send', 'group' => 'masssending', 'sendwhen' => 'now', 'letter' => ['draft.id' => 'offer'],
                'users.url' => 'rfs://upload/offer.csv'], ['track.id' => 33], ['track_id' => 33]],
        'mapped sender and message' => ['send-issue', ['group' => 'personal', 'email' => 'x@y.test',
            'letter' => ['from' => ['email' => 'info@shop.test'], 'subject' => 'Заказ', 'message' => ['text' => 'Готово']]],
            ['action' => 'issue.send', 'group' => 'personal', 'sendwhen' => 'now', 'email' => 'x@y.test',
                'letter' => ['from.email' => 'info@shop.test', 'subject' => 'Заказ', 'message' => ['text' => 'Готово']]],
            ['track.id' => 35], ['track_id' => 35]],
        'enter scenario' => ['start-sequence', ['sequence_id' => 8, 'email' => 'x@y.test'],
            ['action' => 'sequence.member.start', 'id' => 8, 'email' => 'x@y.test'], ['duration' => 0.01], ['duration' => 0.01]],
        'pause scenario' => ['pause-sequence', ['sequence_id' => 8, 'list' => ['a@b.test', 'c@d.test']],
            ['action' => 'sequence.member.pause', 'id' => 8, 'list' => ['a@b.test', 'c@d.test']], ['track.id' => 41], ['track_id' => 41]],
        'resume scenario' => ['resume-sequence', ['sequence_id' => 8, 'group' => 'p10'],
            ['action' => 'sequence.member.resume', 'id' => 8, 'group' => 'p10'], ['track.id' => 42], ['track_id' => 42]],
        'leave scenario' => ['stop-sequence', ['sequence_id' => 8, 'email' => 'a@b.test'],
            ['action' => 'sequence.member.stop', 'id' => 8, 'email' => 'a@b.test'], ['duration' => 0.01], ['duration' => 0.01]],
        'delivery statistics' => ['statistics', ['select' => ['deliv.status'], 'filter' => [['a' => 'deliv.issue.id', 'op' => '==', 'v' => 9]], 'first' => 10],
            ['action' => 'stat.uni', 'select' => ['deliv.status'], 'filter' => [['a' => 'deliv.issue.id', 'op' => '==', 'v' => 9]], 'first' => 10],
            ['list' => [['1']]], ['list' => [['1']]]],
        'asynchronous report' => ['statistics', ['select' => ['count(click.member.email)'], 'result' => [['type' => 'save', 'format' => 'csv']]],
            ['action' => 'stat.uni', 'select' => ['count(click.member.email)'], 'result' => [['type' => 'save', 'format' => 'csv']]],
            ['track.id' => '99'], ['track_id' => '99']],
    ]);

    test('passes the tracker from a scheduled campaign to a status step', function () {
        Http::fakeSequence()->push(['track.id' => '212'])->push(['obj' => ['id' => '212', 'status' => -2]]);
        $accepted = ($this->runStep)('send-issue', ['request_id' => 'order-374', 'sendwhen' => '2027-01-01 09:00'],
            ['group' => 'buyers', 'draft_id' => 'sale']);
        $track = ($this->runStep)('get-track', $accepted);
        expect(Http::recorded()[0][0]->data())->toEqual(['action' => 'issue.send', 'request.id' => 'order-374',
            'group' => 'buyers', 'letter' => ['draft.id' => 'sale'], 'sendwhen' => '2027-01-01 09:00'])
            ->and(Http::recorded()[1][0]->data())->toEqual(['action' => 'track.get', 'id' => '212'])
            ->and($track['status'])->toBe(-2);
    });

    test('reuses the original import tracker when a persisted workflow step is retried', function () {
        $data = new EventData(['body' => ['users_list' => ['caption' => [['datakey' => 'member.email']], 'rows' => [['x@y.test']]]]]);
        $data->id = 'request-17';
        $data->setCurrentStep('flow-2', 'contacts');
        $subsystem = (new SendDataSubsystem(SendsayOperation::ImportMembers))->setProcessOptions(new ProcessOptions(['options' => $this->settings]));
        Http::fakeSequence()->push(['track.id' => 34])
            ->push(['errors' => [['id' => 'repeated_request.id']], 'obj' => ['track.id' => 34]]);
        expect($subsystem->process(clone $data)->getData()['track_id'])->toBe(34)
            ->and($subsystem->process(clone $data)->getData()['track_id'])->toBe(34);
        $requestId = Http::recorded()[0][0]['request.id'];
        expect($requestId)->not->toBeEmpty()->and(Http::recorded()[1][0]['request.id'])->toBe($requestId);
        Http::assertSentCount(2);
    });

    test('rejects conflicting input before sending', function (string $operation, array $input) {
        Http::fake();
        expect(fn () => ($this->runStep)($operation, $input))->toThrow(DomainException::class);
        Http::assertNothingSent();
    })->with([
        ['send-data', ['email' => 'x@y.test', 'obj' => ['base' => ['city' => 'Москва']], 'datakey' => []]],
        ['send-data', ['email' => 'x@y.test', 'fields' => ['city' => null]]],
        ['import-members', ['users_list' => 'csv', 'users_url' => 'rfs://upload/contacts.csv']],
        ['import-members', ['users_list' => [['member' => ['email' => 'x@y.test']]]]],
        ['send-issue', ['group' => 'personal', 'draft_id' => 12]],
        ['send-issue', ['group' => 'personal', 'draft_id' => 12, 'users_list' => [['member' => ['email' => 'a@b.test']], ['member' => ['email' => 'c@d.test']]]]],
        ['send-issue', ['group' => 'buyers', 'draft_id' => 12, 'users_list' => 'member.email,a@b.test']],
        ['statistics', ['select' => []]],
        ['start-sequence', ['sequence_id' => 8, 'email' => 'x@y.test', 'group' => 'buyers']],
    ]);

    test('reports rejection or an ambiguous result without resending the campaign', function (mixed $body, int $status, array $headers, string $message) {
        Http::fakeSequence()->push($body, $status, $headers);
        expect(fn () => ($this->runStep)('send-issue', ['group' => 'buyers', 'draft_id' => 12]))
            ->toThrow(DomainException::class, $message);
        Http::assertSentCount(1);
    })->with([
        'off-site redirect' => ['', 307, ['Location' => 'https://other.example/'], 'перенаправление'],
        'redirect cycle' => [['REDIRECT' => '/general/api/v100/json/test_account'], 200, [], 'цикл'],
        'rate limit' => [['errors' => [['id' => 'rate_limit']]], 503, [], 'rate_limit'],
        'structured error' => [['errors' => [['id' => 'bad_params', 'explain' => ['letter' => ['subject' => 'required']]]]], 200, [], 'subject'],
        'invalid JSON' => ['<html>unavailable</html>', 200, [], 'HTTP 200'],
        'missing tracker' => [['duration' => 0.02], 200, [], 'ID задания'],
    ]);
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
