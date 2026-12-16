<?php

namespace App\Workflows;

use Closure;
use DomainException;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request as EventRequest;
use professionalweb\IntegrationHub\Metrics\Recorder;
use Throwable;

final class WorkflowMetrics
{
    private ?array $usage = null;

    public function listen(): void
    {
        Event::listen(RequestHandled::class, $this->received(...));
        Event::listen(ResponseReceived::class, $this->response(...));
        EventRequest::saved(fn (EventRequest $event) => Recorder::safely(fn () => $this->conveyor($event)));
    }

    private function received(RequestHandled $event): void
    {
        $request = $event->request;
        if (! $request->isMethod('post')) {
            return;
        }
        $source = match (true) {
            $request->is('api/workflows/*/run') => 'webhook',
            $request->is('api/v1/events', 'api/v1/events/*') => 'events',
            $request->is('flows/*/conversation') => 'operator',
            default => null,
        };
        if (! $source) {
            return;
        }
        $data = $request->attributes->get('metrics.delivery', []);
        $code = $event->response->getStatusCode();
        $status = $data['outcome'] ?? ($code >= 400 ? 'rejected' : 'filtered');
        unset($data['outcome']);
        Recorder::call($source, $status, ['http_code' => $code] + $data);
    }

    private function conveyor(EventRequest $event): void
    {
        $key = 'event:'.$event->getId();
        if ($event->wasRecentlyCreated && request()->is('api/v1/events', 'api/v1/events/*')) {
            request()->attributes->set('metrics.delivery', [
                'outcome' => 'accepted', 'request_id' => $event->getId(),
                'flow_id' => $event->getCurrentFlow() ?: null, 'owner_id' => request()->attributes->get('application')?->owner_id,
            ]);
        }
        if ($event->getStatus() === EventData::STATUS_QUEUE && $event->getNextStep() !== '' && $event->getCurrentStep() === '') {
            $flow = $event->processing_info['next_flow'] ?? $event->getCurrentFlow();
            DB::table('metric_events')->insertOrIgnore([
                'id' => $key, 'kind' => 'process', 'source' => 'events', 'request_id' => $event->getId(),
                'status' => 'running', 'occurred_at' => now(), 'started_at' => now()->format('Y-m-d H:i:s.v'),
                'flow_id' => $flow ?: null, 'owner_id' => $flow ? Flow::whereKey($flow)->value('owner_id') : null,
            ]);
        }
        if (in_array($event->getStatus(), [EventData::STATUS_SUCCESS, EventData::STATUS_FAILED], true)) {
            $started = DB::table('metric_events')->where('id', $key)->value('started_at');
            if ($started) {
                Recorder::finish($key, $event->getStatus() === EventData::STATUS_FAILED ? 'conveyor' : null,
                    ['duration_ms' => max(0, (int) Carbon::parse($started)->diffInMilliseconds(now()))]);
            }
        }
    }

    private function response(ResponseReceived $event): void
    {
        if ($this->usage === null) {
            return;
        }
        $this->usage['api_calls']++;
        $this->usage['http_code'] = $event->response->status();
        $operation = $this->usage['operation'];
        if (! str_starts_with($operation, 'ai-')) {
            return;
        }
        $usage = $event->response->json('usage');
        if (! is_array($usage)) {
            return;
        }
        $input = max(0, (int) ($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0));
        $output = max(0, (int) ($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0));
        $this->usage['tokens'] += (int) ($usage['total_tokens'] ?? ($input + $output));
        $prices = config('metrics.prices');
        $rate = $prices[$operation.'/'.($event->request->data()['model'] ?? '')] ?? $prices[$operation] ?? null;
        if (is_numeric($rate[0] ?? null) && is_numeric($rate[1] ?? null) && $input + $output > 0) {
            $this->usage['cost_micros'] = ($this->usage['cost_micros'] ?? 0) + (int) round($input * $rate[0] + $output * $rate[1]);
        }
    }

    public function execute(?string $id, string $operation, Closure $work): array
    {
        if ($id === null || ! config('metrics.enabled')) {
            return $work();
        }
        Recorder::start($id);
        $previous = $this->usage;
        $this->usage = ['operation' => $operation, 'tokens' => 0, 'api_calls' => 0];
        $error = null;
        $start = hrtime(true);
        try {
            return $work();
        } catch (Throwable $e) {
            $http = $e instanceof RequestException ? $e : $e->getPrevious();
            $status = $http instanceof RequestException ? $http->response->status() : ($this->usage['http_code'] ?? 0);
            $error = match (true) {
                $status >= 400 => 'http_'.$status,
                $e instanceof ConnectionException => 'connection',
                $e instanceof DomainException => 'module',
                default => 'internal',
            };
            throw $e;
        } finally {
            $usage = $this->usage;
            $this->usage = $previous;
            unset($usage['operation']);
            Recorder::finish($id, $error, ['duration_ms' => (int) round((hrtime(true) - $start) / 1e6)] + $usage);
        }
    }
}
