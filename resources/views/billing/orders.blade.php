<section>
    <h2 class="mb-3 font-semibold">История подключений и платежей</h2>
    <div class="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
        @forelse($orders as $order)
            <div class="flex flex-wrap items-center justify-between gap-3 p-4 text-sm">
                <div>
                    <p class="font-medium">{{ $order->name }} · {{ \App\Billing\Rubles::format($order->price_minor) }} ₽</p>
                    <p>{{ $order->created_at->format('d.m.Y H:i') }} · {{ ['creating'=>'Создание счёта','unconfirmed'=>'Создание не подтверждено','pending'=>'Ожидает оплаты','paid'=> $order->price_minor === 0 ? 'Пробное подключение' : 'Оплачен','failed'=>'Ошибка оплаты','canceled'=>'Отменён'][$order->status] ?? $order->status }}</p>
                    @if($order->starts_at)<p>Период {{ $order->starts_at->format('d.m.Y H:i') }} – {{ $order->ends_at->format('d.m.Y H:i') }} · Запуски {{ $order->runs_used }}/{{ $order->run_limit }} · Шаги {{ $order->steps_used }}/{{ $order->step_limit }}</p>@endif
                    @isset($order->email)<p>{{ $order->email }}</p>@endisset
                    <p class="break-all text-xs text-slate-500">Счёт {{ $order->id }}</p>
                    @if($order->status === 'unconfirmed')<p>Ожидаем подтверждение PayCloud. При обращении в поддержку укажите номер счёта.</p>@endif
                </div>
                @if($order->owner_id === auth()->user()->uuid && $order->status === 'pending')
                    <div class="flex items-center gap-3">
                        @if($order->checkout_url)<a class="text-blue-700" href="{{ $order->checkout_url }}">Перейти к оплате</a>@endif
                        <form method="POST" action="{{ route('billing.refresh', $order) }}">@csrf<button class="wf-secondary">Проверить оплату</button></form>
                    </div>
                @endif
                @if(request()->routeIs('tariffs.index') && $order->provider_id === null && in_array($order->status, ['creating', 'unconfirmed'], true))
                    @can('manage-tariffs')
                        <form action="{{ route('billing.recover', $order) }}" method="POST" class="space-y-2">
                            @csrf
                            <label class="block">ID транзакции из PayCloud<input class="wf-input" name="payment_id" required maxlength="36"></label>
                            <button class="wf-secondary">Сверить транзакцию</button>
                        </form>
                    @endcan
                @endif
            </div>
        @empty
            <p class="p-4 text-sm text-slate-600">Платежей пока нет.</p>
        @endforelse
    </div>
    {{ $orders->links() }}
</section>
