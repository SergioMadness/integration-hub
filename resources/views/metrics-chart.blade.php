@php
    $values = [];
    foreach ($timeline as $key => $point) {
        $values[$key] = match ($mode) {
            'calls' => [$point['call'], $point['external']],
            'tasks' => [$point['done'], $point['errors']],
            'time' => [$point['success'] + $point['failed'] ? round($point['process_ms'] / ($point['success'] + $point['failed'])) : 0,
                       $point['done'] ? round($point['duration'] / $point['done']) : 0],
            'queue' => [$samples->get($key)?->waiting ?? 0, $samples->get($key)?->age ?? 0],
        };
    }
    $high = max(array_map('max', $values));
    $high += $high % 2;
    $stride = max(1, (int) ceil(count($values) / 6));
@endphp
<div x-show="chart === '{{ $mode }}'" @if($mode !== 'calls') x-cloak @endif>
    <div class="flex flex-wrap gap-x-5 gap-y-1 text-xs text-slate-600">
        <span><span class="mr-1 inline-block size-2.5 rounded-sm bg-indigo-600"></span>{{ $first }}</span>
        <span><span @class(['mr-1 inline-block size-2.5 rounded-sm', 'bg-rose-500' => $mode === 'tasks', 'bg-teal-500' => $mode !== 'tasks'])></span>{{ $second }}</span>
    </div>
    <div class="relative mt-5 mb-7 ml-11 h-36 border-b border-slate-200 text-xs text-slate-500">
        @foreach([100, 50, 0] as $level)
            <div class="absolute w-full border-t border-dashed border-slate-200" style="bottom: {{ $level }}%">
                <span class="absolute right-full mr-2 -translate-y-1/2">{{ $high || ! $level ? number_format($high * $level / 100, 0, ',', ' ') : '' }}</span>
            </div>
        @endforeach
        @if($high)
            <div class="absolute inset-0 flex">
                @foreach($values as $key => [$v1, $v2])
                    @php($date = \Carbon\Carbon::parse($key.($hourly ? ':00:00' : '')))
                    <div class="group relative flex min-w-0 flex-1 items-end justify-center gap-px hover:bg-slate-100/60"
                        tabindex="0" aria-label="{{ $key }} · {{ $first }} {{ $v1 }} · {{ $second }} {{ $v2 }}">
                        <span class="w-[34%] max-w-7 rounded-t-sm bg-indigo-600" style="height:{{ 100*$v1/$high }}%"></span>
                        <span @class(['w-[34%] max-w-7 rounded-t-sm', 'bg-rose-500' => $mode === 'tasks', 'bg-teal-500' => $mode !== 'tasks']) style="height:{{ 100*$v2/$high }}%"></span>
                        <span @class(['pointer-events-none absolute -top-4 z-10 hidden w-max max-w-48 rounded-lg bg-slate-900 p-3 text-xs text-white shadow-lg group-hover:block group-focus:block', 'left-0' => $loop->index < $loop->count / 2, 'right-0' => $loop->index >= $loop->count / 2])>
                            {{ $date->format($hourly ? 'd.m · H:i' : 'd.m.Y') }}<br>{{ $first }} · {{ $v1 }}<br>{{ $second }} · {{ $v2 }}
                        </span>
                        @if($loop->index % $stride === 0)
                            <span class="absolute top-full mt-2 text-[10px] sm:text-xs">{{ $date->format($hourly ? 'H:i' : 'd.m') }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        @else
            <span class="absolute inset-0 m-auto h-fit w-fit bg-white px-3 text-center">{{ $mode === 'queue' && $samples->isNotEmpty() ? 'Ожидающих заданий нет' : 'Нет данных за период' }}</span>
        @endif
    </div>
</div>
