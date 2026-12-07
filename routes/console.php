<?php

use App\Billing\BillingOrder;
use App\Billing\Subscriptions;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('billing:reconcile', function (Subscriptions $subscriptions) {
    BillingOrder::where('status', 'creating')->whereNull('provider_id')->where('created_at', '<', now()->subMinutes(10))
        ->update(['status' => 'unconfirmed']);
    $orders = BillingOrder::whereIn('status', ['pending', 'creating', 'unconfirmed'])->whereNotNull('provider_id')
        ->orderByRaw('case when checked_at is null then 0 else 1 end')->orderBy('checked_at')->oldest()->limit(25)->get();
    $failed = 0;
    foreach ($orders as $order) {
        $order->forceFill(['checked_at' => now()])->save();
        try {
            $subscriptions->reconcile($order);
        } catch (DomainException $exception) {
            $this->warn($order->id.' — '.$exception->getMessage());
            $failed++;
        }
    }

    return $failed ? 1 : 0;
})->purpose('Сверить ожидающие платежи с PayCloud');

Schedule::command('billing:reconcile')->everyFiveMinutes()->withoutOverlapping(20);
