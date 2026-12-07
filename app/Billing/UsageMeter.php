<?php

namespace App\Billing;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UsageMeter
{
    private function __construct(public readonly string $id, private readonly ?string $orderId) {}

    public static function begin(string $owner, string $source, ?string $flow = null): self
    {
        return DB::transaction(function () use ($owner, $source, $flow): self {
            $order = null;
            if ($source !== 'preview') {
                User::where('uuid', $owner)->lockForUpdate()->firstOrFail();
                $now = now();
                $paid = BillingOrder::where('owner_id', $owner)->where('status', 'paid');
                $order = (clone $paid)->where('starts_at', '<=', $now)->where('ends_at', '>', $now)->lockForUpdate()->first();
                if ($order) {
                    abort_if($order->runs_used >= $order->run_limit || $order->steps_used >= $order->step_limit, 402,
                        'Лимит запусков или шагов тарифа исчерпан.');
                    $order->increment('runs_used');
                } else {
                    abort_if(config('billing.require_plan') || $paid->exists(), 402, 'Для запуска нужен действующий тариф.');
                }
            }
            $meter = new self((string) Str::uuid(), $order?->id);
            DB::table('billing_usage')->insert([
                'id' => $meter->id, 'owner_id' => $owner, 'source' => $source, 'flow_id' => $flow,
                'order_id' => $meter->orderId, 'status' => 'running', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $meter;
        });
    }

    public function step(): void
    {
        DB::transaction(function (): void {
            if ($this->orderId && ! BillingOrder::whereKey($this->orderId)->whereColumn('steps_used', '<', 'step_limit')->increment('steps_used')) {
                throw new DomainException('Лимит шагов тарифа исчерпан.');
            }
            DB::table('billing_usage')->where('id', $this->id)->increment('steps', 1, ['updated_at' => now()]);
        });
    }

    public function finish(string $status): void
    {
        DB::table('billing_usage')->where('id', $this->id)->update(['status' => $status, 'updated_at' => now()]);
    }
}
