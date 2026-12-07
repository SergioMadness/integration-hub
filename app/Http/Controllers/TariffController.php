<?php

namespace App\Http\Controllers;

use App\Billing\BillingOrder;
use App\Billing\Rubles;
use App\Billing\Tariff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TariffController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->query('status');
        $tariffs = Tariff::query();
        if (in_array($status, ['published', 'hidden'], true)) {
            $tariffs->where('published', $status === 'published');
        } else {
            $status = 'all';
        }

        return view('billing.admin', [
            'status' => $status,
            'tariffs' => $tariffs->orderBy('name')->orderBy('id')
                ->paginate(20, pageName: 'tariff_page')->appends(['status' => $status]),
            'received' => BillingOrder::where('status', 'paid')->sum('price_minor'),
            'orders' => BillingOrder::join('users', 'users.uuid', '=', 'billing_orders.owner_id')
                ->latest('billing_orders.created_at')->paginate(25, ['billing_orders.*', 'users.email'])
                ->withQueryString()->fragment('billing-report'),
            'usage' => DB::table('billing_usage')->select('source')->selectRaw('count(*) as runs, sum(steps) as steps')
                ->groupBy('source')->get()->keyBy('source'),
        ]);
    }

    public function create(): View
    {
        return view('billing.tariff', ['tariff' => new Tariff]);
    }

    public function edit(Tariff $tariff): View
    {
        return view('billing.tariff', compact('tariff'));
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, new Tariff);
    }

    public function update(Request $request, Tariff $tariff): RedirectResponse
    {
        return $this->save($request, $tariff);
    }

    public function publication(Request $request, Tariff $tariff): RedirectResponse
    {
        $data = $request->validate(['published' => $tariff->isTrial() ? ['required', 'boolean', 'accepted'] : ['required', 'boolean']], [
            'published.accepted' => 'Пробный тариф всегда доступен.',
        ]);
        $tariff->update($data);

        return back(fallback: route('tariffs.index'))->with(
            'success', $tariff->published ? 'Тариф опубликован и доступен для покупки.' : 'Тариф снят с продажи.'
        );
    }

    private function save(Request $request, Tariff $tariff): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'price' => ['required', 'regex:/^\d{1,10}([.,]\d{1,2})?$/D'],
            'days' => ['required', 'integer', 'between:1,3660'], 'run_limit' => ['required', 'integer', 'between:1,1000000000'],
            'step_limit' => ['required', 'integer', 'between:1,1000000000'],
            'published' => $tariff->isTrial() ? ['required', 'accepted'] : ['nullable', 'boolean'],
        ], [
            'required' => 'Заполните поле «:attribute».',
            'name.string' => 'Введите название тарифа.',
            'name.max' => 'Название может содержать до 255 символов.',
            'price.regex' => 'Введите цену в рублях, до 10 цифр и двух знаков после запятой.',
            'integer' => 'Введите целое число.',
            'between' => 'Введите число от :min до :max.',
            'published.boolean' => 'Укажите статус публикации.',
            'published.accepted' => 'Пробный тариф всегда доступен.',
        ], [
            'name' => 'Название', 'price' => 'Цена', 'days' => 'Срок',
            'run_limit' => 'Запуски за период', 'step_limit' => 'Шаги за период',
        ]);
        $minor = Rubles::minor(str_replace(',', '.', (string) $data['price']));
        if ($tariff->isTrial() && $minor !== 0) {
            throw ValidationException::withMessages(['price' => 'Пробный тариф предоставляется бесплатно.']);
        }
        if (! $tariff->isTrial() && ! $minor) {
            throw ValidationException::withMessages(['price' => 'Укажите цену от одной копейки.']);
        }
        unset($data['price']);
        $tariff->fill(array_merge($data, ['price_minor' => $minor, 'published' => $request->boolean('published')]))->save();

        return to_route('tariffs.index')->with('success', 'Тариф сохранён.');
    }
}
