<?php

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use professionalweb\IntegrationHub\Ai\AiOperation;
use professionalweb\IntegrationHub\Ai\Services\ChatCompletions;
use professionalweb\IntegrationHub\Ai\Services\ClaudeCode;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\Messenger\Services\SlackClient;
use professionalweb\IntegrationHub\Messenger\Services\TelegramService;

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'integration-hub-proxy.urls' => ['https://proxy.test/proxy'],
        'integration-hub-proxy.token' => 'proxy-token',
        'integration-hub-messenger.telegram_proxy' => true,
    ]);
});

test('the AI proxy keeps provider credentials inside the envelope and returns the decoded completion', function (AiOperation $provider, string $url, string $authorization) {
    $connection = config('integration-hub-ai.'.$provider->value);
    $connection['api_key'] = 'provider-key';
    $connection['folder_id'] = 'folder';
    $connection['proxy'] = true;
    Http::fake(['https://proxy.test/proxy' => Http::response([
        'status' => 200, 'encoding' => 'base64',
        'body' => base64_encode('{"choices":[{"message":{"content":"Ответ"}}]}'),
    ])]);

    $text = (new ChatCompletions)->generate($provider, $connection, 'model', 'Привет', '', 45);
    $request = Http::recorded()->sole()[0];
    expect($text)->toBe('Ответ')
        ->and($request->method())->toBe('POST')
        ->and($request->header('Authorization'))->toBe(['Bearer proxy-token'])
        ->and($request['url'])->toBe($url)
        ->and($request['method'])->toBe('POST')
        ->and($request['headers']['Authorization'])->toBe($authorization)
        ->and($request['headers'])->not->toHaveKeys(['Host', 'Content-Length'])
        ->and($request['body_encoding'])->toBe('text')
        ->and($request['encoding'])->toBe('base64')
        ->and(json_decode($request['body'], true)['messages'])->toBe([['role' => 'user', 'content' => 'Привет']]);
})->with([
    [AiOperation::OpenAI, 'https://api.openai.com/v1/chat/completions', 'Bearer provider-key'],
    [AiOperation::YandexGPT, 'https://ai.api.cloud.yandex.net/v1/chat/completions', 'Api-Key provider-key'],
]);

test('disabling the proxy for one service leaves the others proxied', function () {
    config(['integration-hub-ai.ai-openai.proxy' => false, 'integration-hub-proxy.token' => null]);
    Http::fake([
        'https://api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'OK']]]]),
        'https://proxy.test/proxy' => Http::response(['status' => 200, 'body' => '{"ok":true}']),
    ]);

    $connection = ['api_key' => 'key'] + config('integration-hub-ai.ai-openai');
    $text = (new ChatCompletions)->generate(AiOperation::OpenAI, $connection, 'model', 'hello', '', 45);
    $result = (new TelegramService('123:test'))->call('sendMessage', ['chat_id' => 1, 'text' => $text]);

    [[$direct], [$proxy]] = Http::recorded()->all();
    expect($direct->header('Authorization'))->toBe(['Bearer key'])
        ->and($proxy->hasHeader('Authorization'))->toBeFalse()
        ->and($proxy['url'])->toBe('https://api.telegram.org/bot123:test/sendMessage')
        ->and(json_decode($proxy['body'], true))->toBe(['chat_id' => 1, 'text' => 'OK'])
        ->and($result)->toBe(['ok' => true]);
});

test('invalid proxy settings stop the call before any credentials are sent', function (string $setting, mixed $value, string $hint) {
    config([$setting => $value]);
    Http::fake();
    expect(fn () => (new TelegramService('test'))->call('getMe'))->toThrow(DomainException::class, $hint);
    Http::assertNothingSent();
})->with([
    ['integration-hub-proxy.urls', ['socks5://proxy.test:1080'], 'TELEGRAM_PROXY_URLS'],
    ['integration-hub-messenger.telegram_proxy_timeout', 0, 'TELEGRAM_PROXY_TIMEOUT'],
]);

test('Claude Code receives only its own forward proxy in the process environment', function () {
    Process::fake(['*' => Process::result('{"is_error":false,"result":"OK"}')]);
    $connection = ['api_key' => 'key', 'https_proxy' => 'http://forward.test:8080'] + config('integration-hub-ai.ai-claude-code');
    (new ClaudeCode)->generate($connection, 'model', 'hello', '', 45);

    Process::assertRan(fn (PendingProcess $process): bool => $process->environment['HTTPS_PROXY'] === 'http://forward.test:8080'
        && ! in_array('proxy-token', $process->environment, true));
    Http::assertNothingSent();
});

test('Telegram rotates proxies and fails over only on a connection failure', function () {
    $urls = ['https://first.test/proxy', 'https://second.test/proxy'];
    config(['integration-hub-proxy.urls' => $urls, 'integration-hub-messenger.telegram_proxy_timeout' => 20]);
    $attempts = [];
    Http::fake(function (Request $request, array $options) use (&$attempts) {
        $attempts[] = $request->url();
        expect($options['timeout'])->toEqual(20)
            ->and($request->header('Authorization'))->toBe(['Bearer proxy-token']);

        return count($attempts) === 1
            ? Http::failedConnection()
            : Http::response(['status' => 200, 'body' => '{"ok":true}', 'encoding' => 'text']);
    });

    $bot = new TelegramService('test');
    expect($bot->call('getMe'))->toBe(['ok' => true]);
    $bot->call('getMe');
    $bot->call('getMe');
    expect(array_slice($attempts, 0, 2))->toEqualCanonicalizing($urls)
        ->and($attempts)->toBe([$attempts[0], $attempts[1], $attempts[1], $attempts[0]]);
});

test('a proxy failure never sends a direct request or replays an already transmitted message', function (int $sentBytes, int $expectedAttempts) {
    $urls = ['https://first.test/proxy', 'https://second.test/proxy'];
    config(['integration-hub-proxy.urls' => $urls]);
    $attempts = [];
    Http::fake(function (Request $request) use (&$attempts, $sentBytes) {
        $attempts[] = $request->url();
        throw new ConnectException('timeout', $request->toPsrRequest(), handlerContext: ['request_size' => $sentBytes]);
    });

    expect(fn () => (new TelegramService('test'))->call('sendMessage', ['text' => 'hello']))
        ->toThrow(ConnectionException::class);
    expect($attempts)->toHaveCount($expectedAttempts)
        ->and(array_unique($attempts))->toHaveCount($expectedAttempts)
        ->and(array_diff($attempts, $urls))->toBeEmpty();
})->with([[0, 2], [100, 1]]);

test('proxy errors are sanitized and never retried', function (array $response, int $status) {
    config(['integration-hub-proxy.urls' => ['https://first.test/proxy', 'https://second.test/proxy']]);
    Http::fake(['*' => Http::response($response, $status)]);
    expect(fn () => (new TelegramService('test'))->call('getMe'))->toThrow(function (DomainException $error) {
        expect($error->getMessage())->toContain('Прокси')->not->toContain('private-details');
    });
    Http::assertSentCount(1);
})->with([
    [['error' => 'private-details'], 502],
    [['error' => 'private-details'], 200],
    [['status' => 200, 'body' => '!private-details', 'encoding' => 'base64'], 200],
]);

test('Slack GET requests keep their query string inside the proxy envelope', function () {
    config(['integration-hub-messenger.slack_proxy' => true]);
    Http::fake(['https://proxy.test/proxy' => Http::response(['status' => 200, 'body' => '{"ok":true}'])]);
    $client = new SlackClient(new ExternalConnection(['endpoint' => SlackClient::ENDPOINT, 'token' => 'slack-token']));
    $client->call('chat.getPermalink', ['channel' => 'C1', 'message_ts' => '123.456']);

    $request = Http::recorded()->sole()[0];
    expect($request->method())->toBe('POST')
        ->and($request['method'])->toBe('GET')
        ->and($request['url'])->toBe(SlackClient::ENDPOINT.'/chat.getPermalink?channel=C1&message_ts=123.456')
        ->and($request->data())->not->toHaveKey('body');
});

test('Slack preserves the upstream rate limit and retry delay without replaying a send', function () {
    config(['integration-hub-messenger.slack_proxy' => true]);
    Http::fake(['https://proxy.test/proxy' => Http::response([
        'status' => 429, 'headers' => ['Retry-After' => ['17']], 'body' => '{}',
    ])]);
    $client = new SlackClient(new ExternalConnection(['endpoint' => SlackClient::ENDPOINT, 'token' => 'slack-token']));

    expect(fn () => $client->call('chat.postMessage', ['text' => 'hello']))->toThrow(DomainException::class, '17 сек.');
    Http::assertSentCount(1);
});

test('Slack proxies all three upload requests without exposing the bot token to the upload URL', function () {
    config(['integration-hub-messenger.slack_proxy' => true]);
    $url = 'https://files.slack.com/upload/v1/abc';
    $bytes = "\x89PNG\x00\xff";
    Http::fake(['https://proxy.test/proxy' => Http::sequence()
        ->push(['status' => 200, 'body' => json_encode(['ok' => true, 'file_id' => 'F1', 'upload_url' => $url])])
        ->push(['status' => 200, 'body' => 'OK'])
        ->push(['status' => 200, 'body' => '{"ok":true,"files":[{"id":"F1"}]}'])]);
    $client = new SlackClient(new ExternalConnection(['endpoint' => SlackClient::ENDPOINT, 'token' => 'slack-token']));
    $result = $client->upload(['content_base64' => base64_encode($bytes), 'filename' => 'a.png', 'channel' => 'C1']);

    [[$reserve], [$upload], [$complete]] = Http::recorded()->all();
    expect($result)->toBe(['channel' => 'C1', 'file_id' => 'F1'])
        ->and($reserve['headers']['Authorization'])->toBe('Bearer slack-token')
        ->and($reserve['headers']['Content-Type'])->toBe('application/x-www-form-urlencoded')
        ->and($upload['url'])->toBe($url)
        ->and($upload['headers'])->not->toHaveKey('Authorization')
        ->and($upload['body_encoding'])->toBe('base64')
        ->and(base64_decode($upload['body'], true))->toBe($bytes)
        ->and($complete['headers']['Authorization'])->toBe('Bearer slack-token');
});
