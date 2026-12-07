<?php

namespace App\Billing;

use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PayCloud
{
    public function checkout(BillingOrder $order, string $email): array
    {
        $data = $this->request('POST', '/payment', [
            'order_id' => $order->id, 'amount' => Rubles::format($order->price_minor), 'currency' => 'RUR',
            'email' => $email, 'return_url' => route('billing.index'), 'locale' => 'ru', 'description' => $order->name,
            'products' => [['id' => $order->tariff_id, 'name' => $order->name, 'price' => Rubles::format($order->price_minor)]],
            'extra_params' => ['ihub_invoice' => $order->id],
        ]);
        $url = $data['redirect'] ?? null;
        if (! Str::isUuid($data['id'] ?? '') || ! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)
            || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new DomainException('PayCloud не вернул корректную платёжную ссылку.');
        }

        return [$data['id'], $url];
    }

    public function status(BillingOrder $order, string $transaction): string
    {
        $data = $this->request('GET', '/payment/'.$transaction, []);
        if (($data['id'] ?? null) !== $transaction || ($data['extra_params']['ihub_invoice'] ?? null) !== $order->id
            || Rubles::minor($data['amount'] ?? null) !== $order->price_minor || ! in_array($data['currency'] ?? null, ['RUB', 'RUR'], true)) {
            throw new DomainException('Данные транзакции PayCloud не совпадают со счётом.');
        }

        return match ($data['status'] ?? null) {
            'success' => 'paid',
            'failed', 'canceled', 'pending' => $data['status'],
            default => throw new DomainException('Неизвестный статус платежа PayCloud.'),
        };
    }

    public function ensureConfigured(): void
    {
        $settings = config('billing.paycloud');
        if (! filled($settings['url']) || parse_url($settings['url'], PHP_URL_SCHEME) !== 'https'
            || ! filled($settings['client_id']) || ! filled($settings['secret'])) {
            throw new DomainException('Для оплаты настройте HTTPS-адрес API, идентификатор и секрет PayCloud.');
        }

    }

    private function request(string $method, string $path, array $data): array
    {
        $this->ensureConfigured();
        $settings = config('billing.paycloud');
        ksort($data, SORT_STRING);
        $signature = md5(http_build_query($data).$settings['secret']);
        $data += ['client_id' => $settings['client_id'], 'signature' => $signature];
        try {
            $response = Http::withoutRedirecting()->timeout(15)->connectTimeout(5)->acceptJson()
                ->send($method, rtrim($settings['url'], '/').$path, [$method === 'GET' ? 'query' : 'json' => $data]);
        } catch (ConnectionException) {
            throw new DomainException('Не удалось связаться с PayCloud.');
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new DomainException('PayCloud не подтвердил запрос.');
        }

        return $response->json();
    }
}
