<?php

use App\Billing\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('guests can explore the landing page and reach registration and sign in', function () {
    $this->get('/')->assertOk()->assertViewIs('landing')
        ->assertSee(route('register'))->assertSee(route('login'))
        ->assertSeeTextInOrder(['Пробный', '0 ₽', 'за 7 дней', 'Один раз на аккаунт', 'Запуски', '100', 'Шаги', '1 000'])
        ->assertSee(route('billing.index').'#trial');
});

test('guests who register from the trial offer return to activation', function () {
    $this->get(route('billing.index'))->assertRedirectToRoute('login');
    $this->get(route('register'))->assertOk();
    $this->post(route('register'), ['name' => 'Проверка', 'email' => 'trial@example.test',
        'password' => 'test-password', 'password_confirmation' => 'test-password'])->assertRedirectToRoute('billing.index');
    $this->get(route('billing.index'))->assertOk()->assertSeeText('Активировать бесплатно');
});

test('guests see the terms of published tariffs in price order on the landing page', function () {
    $terms = ['days' => 21, 'run_limit' => 1000, 'step_limit' => 5000, 'published' => true];
    Tariff::create(['name' => 'Скрытый', 'price_minor' => 100, 'published' => false] + $terms);
    Tariff::create(['name' => 'Расширенный', 'price_minor' => 150000] + $terms);
    Tariff::create(['name' => 'Базовый', 'price_minor' => 49050] + $terms);

    $this->get(route('landing'))->assertOk()
        ->assertSeeTextInOrder(['Базовый', '490,50 ₽', 'за 21 день', 'Запуски', '1 000', 'Шаги', '5 000', 'Расширенный', '1 500 ₽'])
        ->assertDontSeeText('Скрытый')->assertSee(route('billing.index'));
});

test('the guest authentication forms offer VK and email sign in', function (string $page) {
    $this->get(route($page))->assertOk()
        ->assertSee(route('social.redirect', 'vkontakte'))->assertSeeText('Войти через VK')->assertSeeText('Email')
        ->assertDontSee(route('social.redirect', 'google'))->assertDontSeeText('Google');
})->with(['login', 'register']);

test('the workflow dashboard requires sign in', function () {
    $this->get(route('home'))->assertRedirectToRoute('login');
});

test('signed in users can open the landing page on the public host', function () {
    $this->actingAs(User::factory()->make())->get('http://hub.test/')
        ->assertOk()->assertViewIs('landing')->assertSee('http://cp.hub.test/login');
});

test('both landing actions use the control panel subdomain and preserve the port', function () {
    $this->get('http://hub.test:8123/')->assertOk()
        ->assertSee('http://cp.hub.test:8123/login')->assertSee('http://cp.hub.test:8123/register');
    $this->get('http://cp.hub.test:8123/')->assertRedirect('http://cp.hub.test:8123/login');
    $this->get('http://cp.hub.test:8123/login')->assertOk()->assertViewIs('auth.login');

    expect(route('flows.webhook', '123'))->toBe('http://hub.test:8123/api/workflows/123/run');
});

test('old dashboard links and OAuth callbacks take the browser to the corresponding panel page', function () {
    $this->get('https://hub.test/dashboard?timezone=UTC')->assertRedirect('https://cp.hub.test?timezone=UTC');
    $this->get('https://hub.test/auth/google/callback?code=sample&state=sample')
        ->assertRedirect('https://cp.hub.test/auth/google/callback?code=sample&state=sample');
});

test('the landing host cannot handle panel actions or its private API', function () {
    $this->post('http://hub.test/login')->assertMethodNotAllowed();
    $this->getJson('http://hub.test/api/subsystems')->assertNotFound();
    $this->get('http://cp.unconfigured.test/login')->assertNotFound();
});
