<?php

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

test('the landing page and control panel use the same Metrika counter once per page', function (): void {
    config(['services.yandex_metrika.id' => '12345678']);

    $landing = $this->get(route('landing'))->assertOk();
    $panel = $this->actingAs(User::factory()->create())->get(route('home'))->assertOk();

    foreach ([$landing, $panel] as $page) {
        expect(substr_count($page->getContent(), 'data-yandex-metrika-id="12345678"'))->toBe(1)
            ->and(substr_count($page->getContent(), 'https://mc.yandex.ru/watch/12345678'))->toBe(1);
    }

    $this->get(route('home'), ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()->assertDontSee('data-yandex-metrika-id')->assertDontSee('mc.yandex.ru');
});

test('Metrika stays disabled without a valid counter ID', function (?string $id): void {
    config(['services.yandex_metrika.id' => $id]);

    foreach (['landing', 'login'] as $route) {
        $this->get(route($route))->assertOk()->assertDontSee('data-yandex-metrika-id')->assertDontSee('mc.yandex.ru');
    }
})->with([null, '', '0', '-1', '123invalid']);
