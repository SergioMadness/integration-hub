<?php

use GuzzleHttp\Psr7\Request;
use professionalweb\IntegrationHub\Connections\ConnectionNetwork;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use Tests\TestCase;

uses(TestCase::class);

test('public connections accept globally reachable IPv4 and IPv6 addresses', function (string $url) {
    $connection = new ExternalConnection(['endpoint' => $url]);
    expect(fn () => (new ConnectionNetwork)->assertAllowed($connection))->not->toThrow(DomainException::class);
})->with(['https://1.1.1.1', 'https://[2606:4700:4700::1111]']);

test('public admission checks every OAuth destination before spending quota', function (string $field) {
    $settings = ['authorize_url' => 'https://1.1.1.1/auth', 'token_url' => 'https://1.1.1.1/token'];
    $settings[$field] = 'https://[::1]/oauth';
    $connection = new ExternalConnection(['endpoint' => 'https://1.1.1.1']);
    $connection->oauth_settings = $settings;

    expect(fn () => (new ConnectionNetwork)->assertAllowed($connection))->toThrow(DomainException::class);
})->with(['authorize_url', 'token_url']);

test('the transport checks the final destination even when private access changes after admission', function () {
    $trusted = true;
    $network = new ConnectionNetwork(function (string $owner) use (&$trusted): bool {
        return $trusted && $owner === 'operator';
    });
    $connection = new ExternalConnection(['endpoint' => 'https://192.0.2.1']);
    $connection->owner_id = 'operator';
    $network->assertAllowed($connection);
    $transport = $network->handler($connection);
    $trusted = false;

    expect(fn () => $transport(new Request('GET', $connection->endpoint), []))->toThrow(DomainException::class);
});
