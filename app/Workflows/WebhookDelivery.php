<?php

namespace App\Workflows;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final readonly class WebhookDelivery
{
    public string $keyHash;

    public string $bodyHash;

    public function __construct(string $key, string $body)
    {
        abort_unless(preg_match('/^[!-~]{1,255}$/D', $key), 422, 'Idempotency-Key должен содержать от 1 до 255 печатных символов ASCII без пробелов.');
        $this->keyHash = hash('sha256', $key);
        $this->bodyHash = hash('sha256', $body);
    }

    public function existing(string $flowId): ?array
    {
        $run = DB::table('workflow_runs')->where('flow_id', $flowId)->where('delivery_key_hash', $this->keyHash)->first();
        if ($run === null) {
            return null;
        }
        abort_if($run->delivery_body_hash !== $this->bodyHash, 409, 'Для другого тела запроса используйте новый Idempotency-Key.');
        $result = ['run_id' => $run->id, 'status' => $run->status];

        return match ($run->status) {
            'success' => $result + ['output' => Crypt::decrypt($run->delivery_output)],
            'failed' => $result + ['steps' => json_decode($run->steps, true, flags: JSON_THROW_ON_ERROR)],
            default => $result,
        };
    }
}
