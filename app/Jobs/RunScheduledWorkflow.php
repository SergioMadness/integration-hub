<?php

namespace App\Jobs;

use App\Workflows\WorkflowRunner;
use App\Workflows\WorkflowSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class RunScheduledWorkflow implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 120;

    public function __construct(
        public readonly string $flowId,
        public readonly int $version,
        public readonly CarbonImmutable $minute,
    ) {}

    public function uniqueId(): string
    {
        return "{$this->flowId}:{$this->version}:{$this->minute->timestamp}";
    }

    public function handle(WorkflowRunner $runner): void
    {
        $flows = WorkflowSchedule::pending($this->minute)->whereKey($this->flowId)->where('published_version', $this->version);
        $runner->runSaved($flows, [], 'schedule');
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Не удалось запустить процесс по расписанию.', [
            'flow_id' => $this->flowId, 'version' => $this->version, 'minute' => $this->minute->toISOString(),
            'exception' => $exception,
        ]);
    }
}
