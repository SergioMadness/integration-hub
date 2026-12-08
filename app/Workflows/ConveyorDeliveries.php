<?php

namespace App\Workflows;

use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request;

class ConveyorDeliveries
{
    public static function id(EventData $event): string
    {
        return hash('sha256', json_encode([
            $event->getId(), $event->getCurrentFlow(), $event->getCurrentStep(), $event->getNextStep(), $event->getAttemptQty(),
        ], JSON_THROW_ON_ERROR));
    }

    public function reserve(EventData $event, string $processId): void
    {
        DB::table('deployment_conveyor_steps')->insert([
            'id' => self::id($event),
            'request_id' => $event->getId(),
            'process_id' => $processId,
            'expires_at' => now()->addSeconds(config('deployment.step_timeout')),
        ]);
    }

    public function claim(EventData $event): bool
    {
        return DB::table('deployment_conveyor_steps')->where('id', self::id($event))
            ->where('started', false)->where('expires_at', '>', now())->update(['started' => true]) === 1;
    }

    public function complete(EventData $event, string $processId): bool
    {
        return DB::table('deployment_conveyor_steps')->where('id', self::id($event))
            ->where('process_id', $processId)->where('expires_at', '>', now())->delete() === 1;
    }

    public function expire(): void
    {
        DB::table('deployment_conveyor_steps')->where('expires_at', '<=', now())->select(['id', 'request_id'])
            ->chunkById(100, function ($steps): void {
                foreach ($steps as $step) {
                    $this->fail($step->id, $step->request_id);
                }
            });
    }

    public function fail(string $id, string $requestId, ?string $reason = null): void
    {
        DB::transaction(function () use ($id, $requestId, $reason): void {
            $request = Request::lockForUpdate()->find($requestId);
            $step = DB::table('deployment_conveyor_steps')->where('id', $id)->where('request_id', $requestId)->lockForUpdate()->first();
            if (! $step) {
                return;
            }
            DB::table('deployment_conveyor_steps')->where('id', $id)->delete();
            if (! $request || $request->getStatus() !== EventData::STATUS_QUEUE || self::id($request) !== $id) {
                return;
            }
            $message = $reason ?? ($step->started
                ? 'Исполнитель принял задание, но не подтвердил результат. Проверьте результат операции перед повторным запуском.'
                : 'Истекло время ожидания исполнителя.');
            $request->setProcessResponse($step->process_id, $message, false)->stopPropagation()->setStatus(EventData::STATUS_FAILED);
            $request->save();
        });
    }
}
