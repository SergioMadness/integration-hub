<?php

namespace App\Workflows;

use Carbon\CarbonImmutable;
use Closure;
use Cron\CronExpression;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

final class WorkflowSchedule
{
    /** @return array<string, array<int, string|Closure>> */
    public static function rules(bool $required = false): array
    {
        $presence = $required ? 'required' : 'nullable';

        return [
            'schedule_cron' => ['bail', $presence, 'string', 'max:255', self::validateCron(...)],
            'schedule_timezone' => [$presence, 'string', 'max:64', 'timezone'],
        ];
    }

    private static function validateCron(string $attribute, string $value, Closure $fail): void
    {
        $fields = preg_split('/\s+/', $value);
        if (count($fields) !== 5) {
            $fail('В расписании cron должно быть пять полей без секунд. Минимальный интервал — одна минута.');

            return;
        }

        // The cron parser also accepts negative steps and multiple slashes.
        foreach ($fields as $field) {
            foreach (explode(',', $field) as $part) {
                if (! preg_match('~^[^/]+(?:/[1-9][0-9]*)?$~D', $part)) {
                    $fail('Проверьте шаг в расписании cron. Например, */15 означает каждые 15 минут.');

                    return;
                }
            }
        }
        try {
            (new CronExpression($value))->getNextRunDate();
        } catch (Exception) {
            $fail('Проверьте расписание cron. Например, 0 9 * * 1-5 запускает процесс по будням в 09:00.');
        }
    }

    /** @return Builder<Flow> */
    public static function pending(CarbonImmutable $minute): Builder
    {
        return Flow::where('is_active', true)->where('published_version', '>', 0)
            ->whereNotNull('schedule_cron')
            ->where(fn (Builder $query) => $query->whereNull('last_scheduled_at')->orWhere('last_scheduled_at', '<', $minute));
    }
}
