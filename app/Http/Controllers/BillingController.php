<?php

namespace App\Http\Controllers;

use App\Billing\BillingOrder;
use App\Billing\Subscriptions;
use App\Billing\Tariff;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class BillingController extends Controller
{
    public function index(Request $request): View
    {
        $owner = $request->user()->uuid;
        $owned = BillingOrder::where('owner_id', $owner);
        $active = (clone $owned)->where('status', 'paid')->where('starts_at', '<=', now())->where('ends_at', '>', now())->first();
        $usage = DB::table('billing_usage')->where('owner_id', $owner)->select('source')
            ->selectRaw('count(*) as runs, sum(steps) as steps')->groupBy('source')->get()->keyBy('source');

        return view('billing.index', [
            'active' => $active, 'usage' => $usage,
            'orders' => $owned->latest()->paginate(20),
            'tariffs' => Tariff::forSale()->get(),
            'trialClaimed' => BillingOrder::hasClaimedTrial($owner),
        ]);
    }

    public function purchase(Request $request, string $tariff, Subscriptions $subscriptions): RedirectResponse
    {
        $data = $request->validate(['purchase_key' => ['required', 'uuid'], 'price_minor' => ['required', 'integer', 'min:0'],
            'days' => ['required', 'integer'], 'run_limit' => ['required', 'integer'], 'step_limit' => ['required', 'integer']]);
        try {
            $order = $subscriptions->purchase($request->user(), $tariff, $data);
        } catch (DomainException $exception) {
            return to_route('billing.index')->withErrors(['payment' => $exception->getMessage()]);
        }

        return $order->status === 'pending' && $order->checkout_url ? redirect()->away($order->checkout_url) : to_route('billing.index');
    }

    public function refresh(Request $request, string $order, Subscriptions $subscriptions): RedirectResponse
    {
        $record = BillingOrder::where('owner_id', $request->user()->uuid)->findOrFail($order);
        try {
            $subscriptions->reconcile($record);
        } catch (DomainException $exception) {
            return to_route('billing.index')->withErrors(['payment' => $exception->getMessage()]);
        }

        return to_route('billing.index')->with('success', 'Статус платежа обновлён.');
    }

    public function callback(Request $request, Subscriptions $subscriptions): JsonResponse
    {
        $data = $request->validate(['order_id' => ['required', 'uuid'], 'payment_id' => ['required', 'uuid']]);
        $order = BillingOrder::findOrFail($data['order_id']);
        try {
            $subscriptions->reconcile($order, $data['payment_id']);
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }

        return response()->json(['ok' => true]);
    }

    public function recover(Request $request, string $order, Subscriptions $subscriptions): RedirectResponse
    {
        $data = $request->validate(['payment_id' => ['required', 'uuid']]);
        try {
            $subscriptions->reconcile(BillingOrder::findOrFail($order), $data['payment_id']);
        } catch (DomainException $exception) {
            return back()->withErrors(['payment' => $exception->getMessage()]);
        }

        return back()->with('success', 'Платёж сверен с PayCloud.');
    }
}
