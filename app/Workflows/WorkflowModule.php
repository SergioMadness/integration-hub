<?php

namespace App\Workflows;

use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\Code\Sandbox;
use professionalweb\IntegrationHub\DefaultValues\Interfaces\DefaultValuesSubsystem;
use professionalweb\IntegrationHub\IntegrationHubCommon\Events\EventToProcess;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request as EventRequest;
use professionalweb\IntegrationHub\Mapper\Interfaces\MapperSubsystem;
use professionalweb\IntegrationHub\SendData\Services\ConnectedRequest;

class WorkflowModule
{
    public function execute(ProcessOptions $config, array $payload, ?EventData $source = null): array
    {
        $type = $config->getSubsystemId();
        if ($type === 'set-fields') {
            $options = $config->getOptions();
            $result = ($options['keep_input'] ?? false) ? $payload : [];
            foreach ($options['sources'] ?? [] as $field => $source) {
                Arr::set($result, $field, Arr::get($payload, $source));
            }
            foreach ($options['values'] ?? [] as $field => $value) {
                Arr::set($result, $field, $value);
            }

            return $result;
        }
        if (in_array($type, ['default-values', 'mapper'], true)) {
            $handler = app($type === 'default-values' ? DefaultValuesSubsystem::class : MapperSubsystem::class);

            return $handler->setProcessOptions($config)->process(new EventRequest(['body' => $payload]))->getData();
        }
        if ($type === 'execute-code') {
            return app(Sandbox::class)->run($config->getOptions(), $payload);
        }
        if (! config('deployment.enabled') && $config->isRemote()) {
            throw new DomainException('Этот блок требует удалённого обработчика очереди.');
        }

        if ($config->subsystem_id === 'send-data') {
            $options = $config->options;
            if (filled($options['connection_id'] ?? null)) {
                return app(ConnectedRequest::class)->send($options, $config->owner_id, $payload);
            }
            $url = $options['url'] ?? '';
            $method = strtoupper($options['method'] ?? '');
            if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)
                || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
                || ! in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                throw new DomainException('Укажите HTTP(S) URL и метод запроса.');
            }
            $client = Http::withoutRedirecting()->timeout(15)->connectTimeout(5);
            if ($method !== 'GET' && ! ($options['json'] ?? false)) {
                $client->asForm();
            }
            $client->withHeaders($options['headers'] ?? []);
            $response = $client->{strtolower($method)}($url, $payload);
            if (! $response->successful()) {
                throw new DomainException("HTTP-запрос завершился с кодом {$response->status()}.", previous: new RequestException($response));
            }

            return ['response' => $response->json() ?? $response->body()];
        }

        $telegram = $config->subsystem_id === 'telegram-send';
        if ($telegram) {
            $options = $config->getOptions();
            if (blank($options['bot-token'] ?? null)) {
                unset($options['bot-token']);
                $config->options = $options;
            }
            if (blank($options['bot-token'] ?? config('telegram.bot-token'))) {
                throw new DomainException('Укажите токен бота Telegram в настройках блока или TELEGRAM_BOT_TOKEN в .env.');
            }
            if (filled($options['chat_id'] ?? null)) {
                $payload['params']['chat_id'] = $options['chat_id'];
            }
            if (($payload['method'] ?? $options['method'] ?? '') === 'sendMessage') {
                $payload['params'] = $this->telegramMessageParams($payload['params'] ?? [], $options['message_template'] ?? '', $options['template_values'] ?? []);
            }
        }

        $source ??= new EventRequest;
        $source->setData($payload);
        $event = new EventToProcess($source, $config);
        try {
            $result = collect(event($event))->last(fn ($response): bool => $response instanceof EventData);
        } catch (ConnectionException $exception) {
            if (! $telegram) {
                throw $exception;
            }
            throw new DomainException('Не удалось подключиться к Telegram.');
        }
        if ($result === null) {
            throw new DomainException('Для модуля не зарегистрирован обработчик.');
        }
        $output = $result->getData();
        if ($telegram && ($output['telegram_response']['ok'] ?? false) !== true) {
            $code = $output['telegram_response']['error_code'] ?? null;
            throw new DomainException($code ? "Telegram отклонил запрос (код {$code})." : 'Telegram не подтвердил выполнение запроса.');
        }

        return $output;
    }

    public static function telegramOptions(array $options, array $context): array
    {
        preg_match_all('/\{\{\s*@([\pL\pN_-]+(?:\.[\pL\pN_-]+)*)\s*\}\}/u', $options['message_template'] ?? '', $references);
        $options['template_values'] = [];
        foreach ($references[1] as $path) {
            $options['template_values'][$path] = Arr::get($context, $path);
        }

        return $options;
    }

    private function telegramMessageParams(array $params, string $template, array $references): array
    {
        $text = $params['text'] ?? null;
        if (blank($template)) {
            if (is_array($text)) {
                $params['text'] = json_encode($text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            }

            return $params;
        }

        $fields = is_array($text) ? $text : ['text' => $text];
        $params['text'] = preg_replace_callback('/\{\{\s*(@?)([\pL\pN_-]+(?:\.[\pL\pN_-]+)*)\s*\}\}/u', static function (array $match) use ($fields, $references): string {
            $value = ($match[1] === '@' ? ($references[$match[2]] ?? null) : Arr::get($fields, $match[2])) ?? '—';

            return e(is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }, $template);
        $params['parse_mode'] = 'HTML';
        unset($params['entities']);

        return $params;
    }
}
