@php
    $cron = old('schedule_cron', $editing['schedule_cron'] ?? '');
    $timezone = old('schedule_timezone', $editing['schedule_timezone'] ?? '');
@endphp
<div x-data="workflowSchedule" data-preview="{{ route('flows.schedule.preview') }}"
     @if($errors->hasAny(['schedule_cron', 'schedule_timezone'])) data-invalid @endif
     class="border-b border-slate-200 p-4 text-xs">
    <input type="hidden" name="schedule_cron" value="{{ is_string($cron) ? $cron : '' }}" :value="savedCron">
    <input type="hidden" name="schedule_timezone" value="{{ is_string($timezone) ? $timezone : '' }}" :value="savedZone">
    <button type="button" @click="open()" aria-haspopup="dialog" class="group flex w-full cursor-pointer items-start gap-2 text-left hover:text-indigo-700">
        <svg aria-hidden="true" class="size-4 shrink-0 text-indigo-700" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round">
            <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>
        </svg>
        <span class="min-w-0 flex-1">
            <span class="block font-semibold">Запуск по расписанию</span>
            <span class="mt-1 block text-indigo-700" x-text="savedCron ? scheduleLabel(savedCron) : 'Настроить'"></span>
            <span class="mt-0.5 block wrap-anywhere text-slate-500" x-show="savedCron" x-text="savedZone"></span>
        </span>
        <svg aria-hidden="true" class="size-4 text-slate-400 group-hover:text-indigo-700" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="m9 6 6 6-6 6"/>
        </svg>
    </button>
    @if(isset($flow) && $flow->is_active && $flow->schedule_cron)
        <p x-cloak data-live-cron="{{ $flow->schedule_cron }}" data-live-zone="{{ $flow->schedule_timezone }}"
           x-show="savedCron !== $el.dataset.liveCron || savedZone !== $el.dataset.liveZone" class="mt-2 wrap-anywhere text-slate-600">
            <span class="block font-medium">До публикации изменений</span>
            <span data-schedule-label>{{ $flow->schedule_cron }}</span> · {{ $flow->schedule_timezone }}
        </p>
    @endif

    <dialog x-ref="dialog" aria-labelledby="schedule-title" class="wf-dialog text-sm" @close="editing = false">
        <header class="flex items-center justify-between border-b border-slate-200 px-4 py-3 sm:px-5 sm:py-4">
            <h2 id="schedule-title" class="text-base font-semibold">Запуск по расписанию</h2>
            <button type="button" aria-label="Закрыть" class="size-7 cursor-pointer rounded text-slate-500 hover:bg-slate-100" @click="$refs.dialog.close()">✕</button>
        </header>
        <div class="space-y-3 p-4 sm:space-y-4 sm:p-5">
            <label class="block font-medium">Повторять
                <select class="wf-input mt-1" :value="draft.mode" @change="changeMode($event.target.value)">
                    <option value="minutes">По минутам</option>
                    <option value="hours">По часам</option>
                    <option value="daily">Каждый день</option>
                    <option value="weekly">По дням недели</option>
                    <option value="monthly">Каждый месяц</option>
                    <option value="custom">Своё правило (cron)</option>
                </select>
            </label>
            <label x-show="draft.mode === 'minutes'" class="block font-medium">Интервал
                <select class="wf-input mt-1" x-model.number="draft.minutes">
                    <template x-for="n in minutes" :key="n"><option :value="n" x-text="intervalLabel(n, 'minutes')"></option></template>
                </select>
            </label>
            <div x-show="draft.mode === 'hours'" class="grid grid-cols-2 gap-3">
                <label class="font-medium">Интервал
                    <select class="wf-input mt-1" x-model.number="draft.hours">
                        <template x-for="n in hours" :key="n"><option :value="n" x-text="intervalLabel(n, 'hours')"></option></template>
                    </select>
                </label>
                <label class="font-medium">Минута часа
                    <select class="wf-input mt-1" x-model.number="draft.minute">
                        <template x-for="n in 60" :key="n"><option :value="n - 1" x-text="pad(n - 1)"></option></template>
                    </select>
                </label>
            </div>
            <fieldset x-show="draft.mode === 'weekly'">
                <legend class="sr-only">Дни недели</legend>
                <div class="mb-2 flex items-center justify-between gap-2">
                    <span aria-hidden="true" class="font-medium">Дни недели</span>
                    <div class="flex gap-3 text-xs font-medium text-indigo-700">
                        <button type="button" class="cursor-pointer hover:underline" @click="draft.days = [1,2,3,4,5]">Будни</button>
                        <button type="button" class="cursor-pointer hover:underline" @click="draft.days = [6,7]">Выходные</button>
                    </div>
                </div>
                <div class="grid grid-cols-7 gap-1.5">
                    <template x-for="(name, i) in weekdays" :key="name">
                        <button type="button" class="h-10 cursor-pointer rounded-md border text-sm font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600"
                                :class="draft.days.includes(i+1) ? 'border-indigo-700 bg-indigo-700 text-white' : 'border-slate-300 text-slate-600 hover:bg-slate-50'"
                                :aria-pressed="draft.days.includes(i+1)" @click="toggleDay(i+1)" x-text="name"></button>
                    </template>
                </div>
            </fieldset>
            <div x-show="['daily', 'weekly', 'monthly'].includes(draft.mode)" class="flex flex-wrap gap-3">
                <label x-show="draft.mode === 'monthly'" class="min-w-36 flex-1 font-medium">Число месяца
                    <select class="wf-input mt-1" x-model="draft.monthDay">
                        <template x-for="n in 31" :key="n"><option :value="n" x-text="n"></option></template>
                        <option value="L">Последний день</option>
                    </select>
                </label>
                <label class="min-w-32 flex-1 font-medium">Время запуска
                    <input class="wf-input mt-1" type="time" step="60" x-model="draft.time" :disabled="!editing" @keydown.enter.prevent="apply()">
                </label>
            </div>
            <p x-show="draft.mode === 'monthly' && Number(draft.monthDay) > 28" class="text-xs text-amber-800">
                Месяцы без этого числа будут пропущены. Для запуска в конце каждого месяца выберите «Последний день».
            </p>
            <div x-show="draft.mode === 'custom'">
                <label class="block font-medium">Выражение cron
                    <input class="wf-input mt-1 font-mono" maxlength="255" x-model="draft.custom" placeholder="*/15 * * * *"
                           spellcheck="false" aria-describedby="schedule-format" @keydown.enter.prevent="apply()">
                </label>
                <p id="schedule-format" class="mt-1 text-xs text-slate-600">Минута, час, день месяца, месяц, день недели.</p>
            </div>
            <label class="block font-medium">Часовой пояс
                <select class="wf-input mt-1" x-ref="zone" x-model="zone">
                    @foreach(timezone_identifiers_list() as $zone)
                        <option @selected($zone === $timezone)>{{ $zone }}</option>
                    @endforeach
                </select>
            </label>
            <section class="min-h-34 rounded-lg bg-indigo-50 px-4 py-3" aria-live="polite">
                <p x-show="error" role="alert" class="text-rose-800" x-text="error"></p>
                <div x-show="!error">
                    <p class="font-semibold text-indigo-950" x-text="scheduleLabel(cron)"></p>
                    <p class="mt-1 text-xs text-slate-600" x-show="loading">Рассчитываем ближайшие запуски…</p>
                    <p class="mt-1 text-xs text-slate-600" x-show="unavailable">Не удалось рассчитать ближайшие запуски.</p>
                    <div x-show="preview.length" class="mt-2">
                        <p class="text-xs text-slate-600">Ближайшие запуски</p>
                        <ul class="mt-1 space-y-0.5 tabular-nums">
                            <template x-for="(date, i) in preview" :key="i"><li x-text="date"></li></template>
                        </ul>
                    </div>
                </div>
            </section>
            <p class="text-xs text-slate-600">После публикации активный процесс запустится по расписанию без входных данных.</p>
        </div>
        <footer class="sticky bottom-0 flex flex-wrap items-center gap-2 border-t border-slate-200 bg-white px-4 py-2 sm:px-5 sm:py-3">
            <button type="button" x-show="savedCron" class="cursor-pointer py-2 text-sm text-rose-700 hover:underline max-sm:order-last max-sm:w-full" @click="disable()">Отключить расписание</button>
            <div class="ml-auto flex gap-2 max-sm:w-full max-sm:[&>button]:flex-1">
                <button type="button" class="wf-secondary" @click="$refs.dialog.close()">Отмена</button>
                <button type="button" class="wf-primary" :disabled="loading || !!error || !cron" @click="apply()">Применить</button>
            </div>
        </footer>
    </dialog>
</div>
