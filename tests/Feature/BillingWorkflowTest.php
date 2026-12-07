<?php

use App\Billing\BillingOrder;
use App\Billing\Subscriptions;
use App\Billing\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->actingAs($this->owner);
    config(['billing.paycloud' => ['url' => 'https://paycloud.test/api/v1', 'client_id' => 'fixture', 'secret' => 'test-secret']]);
    Http::preventStrayRequests();
});

function publishedTariff(): Tariff
{
    return Tariff::create(['name' => 'Старт', 'price_minor' => 12345, 'days' => 30, 'run_limit' => 2, 'step_limit' => 3, 'published' => true]);
}

function purchaseTerms(Tariff $tariff): array
{
    return $tariff->only(['price_minor', 'days', 'run_limit', 'step_limit']) + ['purchase_key' => (string) Str::uuid()];
}

test('each account can activate the trial once without a payment gateway', function () {
    config(['billing.paycloud' => ['url' => null, 'client_id' => null, 'secret' => null], 'billing.require_plan' => false]);
    $nodes = [
        'start' => ['id' => 'start', 'subsystem' => 'start', 'next' => ['tag']],
        'tag' => ['id' => 'tag', 'subsystem' => 'default-values', '_process_options' => ['map' => ['queue' => 'normal']]],
    ];
    $this->post(route('flows.store'), ['name' => 'Пробный процесс', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $run = route('flows.run', Flow::sole());
    $input = ['id' => 'sample'];
    $moduleOutput = $input + ['queue' => 'normal'];
    $this->postJson($run, ['input' => $input])->assertOk()->assertJsonPath('output', $moduleOutput);

    $trial = Tariff::forSale()->where('price_minor', 0)->sole();
    $terms = purchaseTerms($trial);
    $activate = route('billing.purchase', $trial);
    $this->post($activate, $terms)->assertRedirectToRoute('billing.index')->assertSessionHasNoErrors();
    $order = BillingOrder::sole();
    expect($order->price_minor)->toBe(0)->and($order->provider_id)->toBeNull()
        ->and($order->starts_at->isToday())->toBeTrue()->and($order->ends_at->equalTo($order->starts_at->addDays(7)))->toBeTrue()
        ->and($order->run_limit)->toBe(100)->and($order->step_limit)->toBe(1000);
    $this->post($activate, $terms)->assertSessionHasNoErrors();
    $this->post($activate, purchaseTerms($trial))->assertSessionHasErrors('payment');
    $this->get(route('billing.index'))->assertSeeText('Пробное подключение')->assertDontSeeText('Активировать бесплатно');

    $this->postJson($run, ['input' => $input])->assertOk()->assertJsonPath('output', $moduleOutput);
    expect($order->fresh()->runs_used)->toBe(1)->and($order->fresh()->steps_used)->toBe(2);
    $this->travel(7)->days();
    $this->postJson($run, ['input' => []])->assertPaymentRequired();
    $this->post($activate, purchaseTerms($trial))->assertSessionHasErrors('payment');
    $this->assertDatabaseCount('billing_orders', 1);
    $this->actingAs(User::factory()->create())->post($activate, purchaseTerms($trial))->assertSessionHasNoErrors();
    $this->assertDatabaseCount('billing_orders', 2);
    Http::assertNothingSent();
});

test('the published trial stays free and paid offers cannot be claimed for zero', function () {
    config(['billing.admins' => [$this->owner->uuid]]);
    $trial = Tariff::where('price_minor', 0)->sole();
    $fields = $trial->only(['name', 'days', 'run_limit', 'step_limit']) + ['published' => 1, 'price' => '0'];
    $this->post(route('tariffs.store'), $fields)->assertSessionHasErrors('price');
    $this->put(route('tariffs.update', $trial), array_merge($fields, ['price' => '25']))->assertSessionHasErrors('price');
    $this->put(route('tariffs.update', $trial), array_merge($fields, ['published' => 0]))->assertSessionHasErrors('published');
    $this->patch(route('tariffs.publication', $trial), ['published' => 0])->assertSessionHasErrors('published');
    $this->put(route('tariffs.update', $trial), $fields)->assertSessionHasNoErrors();
    $paid = publishedTariff();
    $this->post(route('billing.purchase', $paid), array_merge(purchaseTerms($paid), ['price_minor' => 0]))->assertSessionHasErrors('payment');
    expect(Tariff::forSale()->where('price_minor', 0)->sole()->is($trial))->toBeTrue();
    $this->assertDatabaseCount('billing_orders', 0);
    Http::assertNothingSent();
});

test('a buyer sees the scope of personal integrations before starting checkout', function () {
    $tariff = publishedTariff();
    $this->get(route('billing.index'))->assertSee('публичных HTTPS-адресов')->assertSee('права оператора');
    Http::fake(['*/payment' => Http::response(['id' => (string) Str::uuid(), 'redirect' => 'https://checkout.test/pay'])]);
    $this->post(route('billing.purchase', $tariff), purchaseTerms($tariff))->assertRedirect('https://checkout.test/pay');
    $this->assertDatabaseCount('billing_orders', 1);
});

test('an early verified callback survives a late checkout response or a lost response', function (bool $lost) {
    $transaction = (string) Str::uuid();
    Http::fake(function (Request $request) use ($transaction, $lost) {
        $order = BillingOrder::sole();
        if ($request->method() === 'POST') {
            expect($order->status)->toBe('creating')->and($order->provider_id)->toBeNull();
            app(Subscriptions::class)->reconcile($order, $transaction);

            return $lost ? Http::failedConnection()($request) : Http::response(['id' => $transaction, 'redirect' => 'https://checkout.test/pay']);
        }

        return Http::response(['id' => $transaction, 'status' => 'success', 'amount' => '123.45', 'currency' => 'RUB',
            'extra_params' => ['ihub_invoice' => $order->id]]);
    });
    $tariff = publishedTariff();
    $terms = purchaseTerms($tariff);
    $this->post(route('billing.purchase', $tariff), $terms)->assertRedirectToRoute('billing.index')->assertSessionHasNoErrors();
    $order = BillingOrder::sole();
    expect($order->provider_id)->toBe($transaction)->and($order->status)->toBe('paid');
    $this->post(route('billing.purchase', $tariff), $terms)->assertRedirectToRoute('billing.index');
    $this->postJson(route('billing.callback'), ['order_id' => $order->id, 'payment_id' => $transaction])->assertOk();
    expect($order->fresh()->ends_at->equalTo($order->ends_at))->toBeTrue();
    Http::assertSentCount(2);
})->with([false, true]);

test('an unresolved checkout can be recovered only with a verified matching provider transaction', function () {
    $transaction = (string) Str::uuid();
    $invoice = (string) Str::uuid();
    $tariff = publishedTariff();
    Http::fake(function (Request $request) use ($transaction, &$invoice) {
        if ($request->method() === 'POST') {
            return Http::response([], 503);
        }

        return Http::response(['id' => $transaction, 'status' => 'success', 'amount' => '123.45', 'currency' => 'RUB',
            'extra_params' => ['ihub_invoice' => $invoice]]);
    });
    $this->post(route('billing.purchase', $tariff), purchaseTerms($tariff))->assertSessionHasErrors('payment');
    $order = BillingOrder::sole();
    expect($order->status)->toBe('unconfirmed')->and($order->provider_id)->toBeNull();
    $callback = ['order_id' => $order->id, 'payment_id' => $transaction];
    $this->postJson(route('billing.callback'), $callback)->assertServiceUnavailable();
    expect($order->fresh()->provider_id)->toBeNull();
    $this->post(route('billing.recover', $order), $callback)->assertForbidden();
    $order->forceFill(['status' => 'creating', 'created_at' => now()->subHour()])->save();
    $this->artisan('billing:reconcile')->assertSuccessful();
    expect($order->fresh()->status)->toBe('unconfirmed');
    config(['billing.admins' => [$this->owner->uuid]]);
    $this->get(route('tariffs.index'))->assertSee(route('billing.recover', $order));
    $invoice = $order->id;
    $this->post(route('billing.recover', $order), $callback)->assertSessionHasNoErrors();
    expect($order->fresh()->provider_id)->toBe($transaction)->and($order->fresh()->status)->toBe('paid');
    $this->postJson(route('billing.callback'), $callback)->assertOk();
    $this->assertDatabaseCount('billing_orders', 1);
});

test('only tariff administrators can publish or edit offers and stale prices cannot be charged', function () {
    $fields = ['name' => 'Старт', 'price' => '123,45', 'days' => 30, 'run_limit' => 2, 'step_limit' => 3, 'published' => 1];
    $this->post(route('tariffs.store'), $fields)->assertForbidden();
    config(['billing.admins' => [$this->owner->uuid]]);
    $this->post(route('tariffs.store'), $fields)->assertSessionHasNoErrors();
    $tariff = Tariff::where('name', $fields['name'])->sole();
    expect($tariff->price_minor)->toBe(12345);
    $old = purchaseTerms($tariff);
    $this->put(route('tariffs.update', $tariff), array_merge($fields, ['price' => '130.00']))->assertSessionHasNoErrors();
    $this->post(route('billing.purchase', $tariff), $old)->assertSessionHasErrors('payment');
    $this->get(route('tariffs.index'))->assertOk()->assertSee('130.00');
    expect(BillingOrder::count())->toBe(0);
    Http::assertNothingSent();
});

test('the tariff panel and its actions are restricted to billing administrators', function () {
    $tariff = publishedTariff();
    $this->get(route('home'))->assertDontSee(route('tariffs.index'));
    $this->get(route('tariffs.index'))->assertForbidden();
    $this->get(route('tariffs.create'))->assertForbidden();
    $this->get(route('tariffs.edit', $tariff))->assertForbidden();
    $this->put(route('tariffs.update', $tariff), [])->assertForbidden();
    $this->patch(route('tariffs.publication', $tariff), ['published' => 0])->assertForbidden();
    expect($tariff->fresh()->published)->toBeTrue();

    $this->post(route('logout'));
    $this->get(route('tariffs.index'))->assertRedirectToRoute('login');
    $this->patch(route('tariffs.publication', $tariff), ['published' => 0])->assertRedirectToRoute('login');
});

test('an administrator can manage sale availability directly from the filtered catalog', function () {
    config(['billing.admins' => [$this->owner->uuid]]);
    $this->get(route('home'))->assertSee(route('tariffs.index'));
    $this->get(route('tariffs.create'))->assertOk()->assertSee('Новый тариф');
    $fields = ['name' => 'План команды', 'price' => '49,90', 'days' => 14, 'run_limit' => 20, 'step_limit' => 50];
    $this->post(route('tariffs.store'), $fields)->assertRedirectToRoute('tariffs.index');
    $tariff = Tariff::where('name', $fields['name'])->sole();
    $terms = purchaseTerms($tariff);
    $this->get(route('tariffs.edit', $tariff))->assertOk()->assertSee('49.90');
    $this->get(route('billing.index'))->assertDontSee($tariff->name);

    $hidden = route('tariffs.index', ['status' => 'hidden']);
    $published = route('tariffs.index', ['status' => 'published']);
    $this->get($published)->assertDontSee($tariff->name);
    $this->get($hidden)->assertSee($tariff->name)->assertSee(route('tariffs.publication', $tariff));
    $this->from($hidden)->patch(route('tariffs.publication', $tariff), ['published' => 1])->assertRedirect($hidden);
    $this->patch(route('tariffs.publication', $tariff), ['published' => 1])->assertSessionHasNoErrors();
    $this->get($hidden)->assertDontSee($tariff->name);
    $this->get($published)->assertSee($tariff->name)->assertSee('Снять с продажи');
    $this->get(route('billing.index'))->assertSee($tariff->name);

    $this->patch(route('tariffs.publication', $tariff), ['published' => 'invalid'])->assertSessionHasErrors('published');
    expect($tariff->fresh()->published)->toBeTrue();
    $this->patch(route('tariffs.publication', $tariff), ['published' => 0])->assertSessionHasNoErrors();
    $this->get(route('billing.index'))->assertDontSee($tariff->name);
    $this->post(route('billing.purchase', $tariff), $terms)->assertNotFound();
    expect($tariff->fresh()->price_minor)->toBe(4990);
    Http::assertNothingSent();
});

test('the tariff form keeps the entered values and explains invalid terms', function () {
    config(['billing.admins' => [$this->owner->uuid]]);
    $tariff = publishedTariff();
    $edit = route('tariffs.edit', $tariff);
    $this->from($edit)->put(route('tariffs.update', $tariff), [
        'name' => 'Новые условия', 'price' => '0,001', 'days' => 0, 'run_limit' => -1, 'step_limit' => '',
    ])->assertRedirect($edit)->assertSessionHasErrors(['price', 'days', 'run_limit', 'step_limit']);
    $this->withCookie(config('session.cookie'), session()->getId())->get($edit)
        ->assertOk()->assertSee('Новые условия')->assertSee('Введите цену в рублях')
        ->assertSee('Введите число от 1 до 3660')->assertSee('Заполните поле «Шаги за период».');
    expect($tariff->fresh()->price_minor)->toBe(12345);
});

test('only a verified PayCloud transaction activates the frozen offer and duplicates do not extend it', function () {
    $tariff = publishedTariff();
    $terms = purchaseTerms($tariff);
    $transaction = (string) Str::uuid();
    $state = 'pending';
    $amount = '100.00';
    Http::fake(function (Request $request) use ($transaction, &$state, &$amount) {
        if ($request->method() === 'POST') {
            $data = $request->data();
            $signature = $data['signature'];
            unset($data['client_id'], $data['signature']);
            ksort($data, SORT_STRING);
            expect($signature)->toBe(md5(http_build_query($data).'test-secret'))->and($data['amount'])->toBe('123.45');

            return Http::response(['id' => $transaction, 'redirect' => 'https://checkout.test/pay']);
        }

        return Http::response(['id' => $transaction, 'status' => $state, 'amount' => $amount, 'currency' => 'RUB',
            'extra_params' => ['ihub_invoice' => BillingOrder::sole()->id]]);
    });
    $this->post(route('billing.purchase', $tariff), $terms)->assertRedirect('https://checkout.test/pay');
    $this->post(route('billing.purchase', $tariff), $terms)->assertRedirect('https://checkout.test/pay');
    Http::assertSentCount(1);
    $order = BillingOrder::sole();
    $tariff->update(['price_minor' => 80000, 'days' => 1]);
    $callback = ['order_id' => $order->id, 'payment_id' => $transaction, 'action' => 'success'];
    $this->postJson(route('billing.callback'), array_merge($callback, ['payment_id' => (string) Str::uuid()]))->assertUnprocessable();
    $this->postJson(route('billing.callback'), $callback)->assertServiceUnavailable();
    expect($order->fresh()->paid_at)->toBeNull();
    $amount = '123.45';
    $this->postJson(route('billing.callback'), $callback)->assertOk();
    expect($order->fresh()->status)->toBe('pending');
    $state = 'success';
    $this->artisan('billing:reconcile')->assertSuccessful();
    $order->refresh();
    expect($order->ends_at->equalTo($order->starts_at->addDays(30)))->toBeTrue()->and($order->status)->toBe('paid');
    $this->postJson(route('billing.callback'), $callback)->assertOk();
    expect($order->fresh()->ends_at->equalTo($order->ends_at))->toBeTrue();
    $this->get(route('billing.index'))->assertOk()->assertSee('123.45');
    $this->actingAs(User::factory()->create())->post(route('billing.refresh', $order))->assertNotFound();
});

test('paid renewals follow existing periods and a canceled payment grants no quota', function () {
    $tariff = publishedTariff();
    $period = new BillingOrder;
    $period->forceFill(purchaseTerms($tariff) + ['owner_id' => $this->owner->uuid, 'name' => $tariff->name, 'tariff_id' => $tariff->id,
        'status' => 'paid', 'paid_at' => now(), 'starts_at' => now(), 'ends_at' => now()->addDays(2)])->save();
    $new = new BillingOrder;
    $new->forceFill(purchaseTerms($tariff) + ['owner_id' => $this->owner->uuid, 'name' => $tariff->name, 'tariff_id' => $tariff->id,
        'status' => 'pending', 'provider_id' => (string) Str::uuid()])->save();
    $state = 'canceled';
    Http::fake(function () use ($new, &$state) {
        return Http::response(['id' => $new->provider_id, 'status' => $state, 'currency' => 'RUB', 'amount' => '123.4500',
            'extra_params' => ['ihub_invoice' => $new->id]]);
    });
    $this->postJson(route('billing.callback'), ['order_id' => $new->id, 'payment_id' => $new->provider_id])->assertOk();
    expect($new->fresh()->starts_at)->toBeNull()->and($new->fresh()->status)->toBe('canceled');
    $state = 'success';
    $this->postJson(route('billing.callback'), ['order_id' => $new->id, 'payment_id' => $new->provider_id])->assertOk();
    expect($new->fresh()->starts_at->equalTo($period->fresh()->ends_at))->toBeTrue();
});

test('historical runs retain their steps and never debit a subscription', function () {
    $nodes = ['start' => ['id' => 'start', 'subsystem' => 'start']];
    $this->post(route('flows.store'), ['name' => 'history', 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $id = (string) Str::uuid();
    DB::table('workflow_runs')->insert(['id' => $id, 'flow_id' => Flow::sole()->id, 'source' => 'manual',
        'status' => 'success', 'steps' => '[{"id":"start"}]', 'created_at' => now(), 'updated_at' => now()]);
    $import = require database_path('migrations/2026_12_06_175306_import_existing_workflow_usage.php');
    $import->up();
    $import->up();
    expect(DB::table('billing_usage')->count())->toBe(1);
    $this->assertDatabaseHas('billing_usage', ['id' => $id, 'owner_id' => $this->owner->uuid, 'steps' => 1, 'order_id' => null]);
});

test('manual and webhook traffic share quotas and preview never consumes paid units', function () {
    config(['billing.require_plan' => true]);
    $nodes = ['start' => ['id' => 'start', 'subsystem' => 'start', 'next' => ['done']],
        'done' => ['id' => 'done', 'subsystem' => 'default-values']];
    $this->post(route('flows.store'), ['name' => 'meter', 'flow_data' => json_encode($nodes), 'is_active' => 1])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $this->postJson(route('flows.run', $flow), ['input' => []])->assertPaymentRequired();
    $tariff = publishedTariff();
    $order = new BillingOrder;
    $order->forceFill(purchaseTerms($tariff) + ['owner_id' => $this->owner->uuid, 'tariff_id' => $tariff->id, 'name' => $tariff->name,
        'status' => 'paid', 'paid_at' => now(), 'starts_at' => now(), 'ends_at' => now()->addDay()])->save();
    $this->postJson(route('flows.preview'), ['input' => [], 'nodes' => $nodes])->assertJsonPath('status', 'success');
    expect($order->fresh()->runs_used)->toBe(0);
    $this->postJson(route('flows.run', $flow), ['input' => []])->assertJsonPath('status', 'success');
    $token = $this->postJson(route('flows.webhook-token', $flow))->json('token');
    $this->withToken($token)->postJson(route('flows.webhook', $flow), ['value' => 1])->assertUnprocessable()
        ->assertJsonPath('step.id', 'done');
    expect($order->fresh()->runs_used)->toBe(2)->and($order->fresh()->steps_used)->toBe(3)
        ->and(DB::table('billing_usage')->where('source', 'preview')->value('steps'))->toBe(2)
        ->and(DB::table('billing_usage')->where('source', 'webhook')->value('steps'))->toBe(1);
    $this->postJson(route('flows.run', $flow), ['input' => []])->assertPaymentRequired();
    $this->travel(2)->days();
    $this->postJson(route('flows.run', $flow), ['input' => []])->assertPaymentRequired();
});
