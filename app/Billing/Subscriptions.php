<?php

namespace App\Billing;

use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Subscriptions
{
    public function __construct(private readonly PayCloud $gateway) {}

    public function purchase(User $user, string $tariffId, array $offer): BillingOrder
    {
        $order = DB::transaction(function () use ($user, $tariffId, $offer): BillingOrder {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = BillingOrder::where('owner_id', $user->uuid)->where('purchase_key', $offer['purchase_key'])->first();
            if ($existing) {
                abort_if($existing->tariff_id !== $tariffId, 409);

                return $existing;
            }
            $tariff = Tariff::where('published', true)->sharedLock()->findOrFail($tariffId);
            foreach (['price_minor', 'days', 'run_limit', 'step_limit'] as $field) {
                if ((int) $tariff->$field !== (int) $offer[$field]) {
                    throw new DomainException('Условия тарифа изменились. Проверьте новую цену и лимиты перед оплатой.');
                }
            }
            $order = new BillingOrder;
            $order->forceFill($tariff->only(['name', 'price_minor', 'days', 'run_limit', 'step_limit']) + [
                'owner_id' => $user->uuid, 'tariff_id' => $tariff->id, 'purchase_key' => $offer['purchase_key'], 'status' => 'creating',
            ]);
            if ($tariff->isTrial()) {
                if (BillingOrder::hasClaimedTrial($user->uuid)) {
                    throw new DomainException('Пробный тариф уже был подключён к этому аккаунту.');
                }
                $this->activatePeriod($order);
            } else {
                $this->gateway->ensureConfigured();
                $order->save();
            }

            return $order;
        });
        if (! $order->wasRecentlyCreated || $order->price_minor === 0) {
            return $order;
        }
        try {
            [$id, $url] = $this->gateway->checkout($order, $user->email);
        } catch (DomainException $exception) {
            BillingOrder::whereKey($order->id)->where('status', 'creating')->whereNull('provider_id')->update(['status' => 'unconfirmed']);
            $order->refresh();
            if ($order->provider_id !== null) {
                return $order;
            }
            throw $exception;
        }

        return DB::transaction(function () use ($order, $id, $url): BillingOrder {
            $current = BillingOrder::lockForUpdate()->findOrFail($order->id);
            if ($current->provider_id !== null && $current->provider_id !== $id) {
                throw new DomainException('Идентификатор транзакции PayCloud не совпадает с подтверждённым счётом.');
            }
            $current->provider_id = $id;
            $current->checkout_url = $url;
            if (in_array($current->status, ['creating', 'unconfirmed'], true)) {
                $current->status = 'pending';
            }
            $current->save();

            return $current;
        });
    }

    public function reconcile(BillingOrder $order, ?string $transaction = null): void
    {
        abort_if($order->price_minor === 0, 422, 'У пробного тарифа нет платежа для сверки.');
        $transaction ??= $order->provider_id;
        if (! $transaction) {
            throw new DomainException('Для сверки требуется идентификатор транзакции PayCloud.');
        }
        abort_if($order->provider_id !== null && $order->provider_id !== $transaction, 422);
        if ($order->status === 'paid') {
            return;
        }
        $status = $this->gateway->status($order, $transaction);
        DB::transaction(function () use ($order, $status, $transaction): void {
            User::where('uuid', $order->owner_id)->lockForUpdate()->firstOrFail();
            $current = BillingOrder::lockForUpdate()->findOrFail($order->id);
            abort_if($current->provider_id !== null && $current->provider_id !== $transaction, 422);
            if ($current->status === 'paid' || ($status === 'pending' && in_array($current->status, ['failed', 'canceled'], true))) {
                return;
            }
            $current->provider_id = $transaction;
            $current->checked_at = now();
            if ($status === 'paid') {
                $this->activatePeriod($current);

                return;
            }
            $current->status = $status;
            $current->save();
        });
    }

    private function activatePeriod(BillingOrder $order): void
    {
        $now = now();
        $lastEnd = BillingOrder::where('owner_id', $order->owner_id)->where('status', 'paid')->max('ends_at');
        $start = $lastEnd ? $now->max(Carbon::parse($lastEnd)) : $now;
        $order->status = 'paid';
        $order->paid_at = $order->price_minor > 0 ? $now : null;
        $order->starts_at = $start;
        $order->ends_at = $start->copy()->addDays($order->days);
        $order->save();
    }
}
