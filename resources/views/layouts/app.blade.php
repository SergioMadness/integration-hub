<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Панель управления') — {{ config('app.name') === 'Laravel' ? 'Integration Hub' : config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>[x-cloak]{display:none!important}</style>
    @stack('styles')
</head>
<body class="min-h-screen bg-gray-50 text-gray-900 antialiased">
@unless(request()->routeIs('metrics.*'))
    @include('yandex-metrika')
@endunless

@if(request()->routeIs('flows.create', 'flows.edit', 'templates.edit'))
    @yield('content')
@elseif(auth()->check())
<div class="flex min-h-screen">
    {{-- Sidebar --}}
    <aside x-data="{
               collapsed: window.matchMedia('(max-width: 767px)').matches || localStorage.getItem('sidebar-collapsed') === 'true',
               toggle() {
                   this.collapsed = !this.collapsed;
                   localStorage.setItem('sidebar-collapsed', this.collapsed);
               }
           }"
           :class="collapsed ? 'w-14' : 'w-56'"
           class="flex flex-col border-r border-gray-200 bg-white transition-all duration-200 overflow-hidden shrink-0">

        {{-- Header --}}
        <div class="flex h-14 shrink-0 items-center border-b border-gray-200 px-3"
             :class="collapsed ? 'justify-center' : 'justify-between'">
            <span x-show="!collapsed" x-cloak class="truncate font-semibold text-gray-900">Integration Hub</span>
            <button type="button" @click="toggle()" :aria-label="collapsed ? 'Развернуть меню' : 'Свернуть меню'"
                    class="cursor-pointer rounded-lg p-1.5 text-gray-400 transition hover:bg-gray-100 hover:text-gray-600 shrink-0">
                <svg class="h-4 w-4 transition-transform duration-200" :class="collapsed ? 'rotate-180' : ''"
                     fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7"/>
                </svg>
            </button>
        </div>

        {{-- Nav --}}
        <nav class="flex flex-1 flex-col gap-1 overflow-hidden p-2">
            <a href="{{ route('home') }}"
               :class="collapsed ? 'justify-center' : 'px-3'"
               :title="collapsed ? 'Главная' : null"
               class="flex items-center gap-2 rounded-lg py-2 text-sm font-medium transition
                      {{ request()->routeIs('home') ? 'bg-blue-50 text-blue-700' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900' }}">
                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                          d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>
                </svg>
                <span x-show="!collapsed" x-cloak>Главная</span>
            </a>

            <a href="{{ route('flows.index') }}"
               :class="collapsed ? 'justify-center' : 'px-3'"
               :title="collapsed ? 'Процессы' : null"
               class="flex items-center gap-2 rounded-lg py-2 text-sm font-medium transition
                      {{ request()->routeIs('flows.*') ? 'bg-blue-50 text-blue-700' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900' }}">
                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                          d="M9 17V7m0 10a2 2 0 01-2 2H5a2 2 0 01-2-2v-2a2 2 0 012-2h2a2 2 0 012 2m0 0V9a2 2 0 012-2h2a2 2 0 012 2v2M9 7a2 2 0 012-2h2a2 2 0 012 2v4"/>
                </svg>
                <span x-show="!collapsed" x-cloak>Процессы</span>
            </a>
            <a href="{{ route('billing.index') }}" :title="collapsed ? 'Тариф и использование' : null"
               :class="collapsed ? 'justify-center' : 'px-3'"
               class="flex items-center gap-2 rounded-lg py-2 text-sm font-medium {{ request()->routeIs('billing.index') ? 'bg-blue-50 text-blue-700' : 'text-gray-600 hover:bg-gray-100' }}">
                <span class="w-4 text-center" aria-hidden="true">₽</span><span x-show="!collapsed" x-cloak>Тариф и использование</span>
            </a>
            @can('view-system-metrics')
                <a href="{{ route('metrics.index') }}" aria-label="Мониторинг"
                   :title="collapsed ? 'Мониторинг' : null" :class="collapsed ? 'justify-center' : 'px-3'"
                   @if(request()->routeIs('metrics.*')) aria-current="page" @endif
                   class="flex items-center gap-2 rounded-lg py-2 text-sm font-medium {{ request()->routeIs('metrics.*') ? 'bg-blue-50 text-blue-700' : 'text-gray-600 hover:bg-gray-100' }}">
                    <svg class="size-4 shrink-0" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M2 12h5l3-9 4 18 3-9h5"/></svg>
                    <span x-show="!collapsed" x-cloak>Мониторинг</span>
                </a>
            @endcan
            @can('manage-tariffs')
                <div class="mt-3 border-t border-gray-200 pt-3">
                    <a href="{{ route('tariffs.index') }}" aria-label="Управление тарифами"
                       :title="collapsed ? 'Управление тарифами' : null" :class="collapsed ? 'justify-center' : 'px-3'"
                       @if(request()->routeIs('tariffs.*')) aria-current="page" @endif
                       class="flex items-center gap-2 rounded-lg py-2 text-sm font-medium {{ request()->routeIs('tariffs.*') ? 'bg-blue-50 text-blue-700' : 'text-gray-600 hover:bg-gray-100' }}">
                        <svg aria-hidden="true" class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round">
                            <path d="M4 7h8m5 0h3M4 17h3m5 0h8"/><circle cx="14.5" cy="7" r="2.5"/><circle cx="9.5" cy="17" r="2.5"/>
                        </svg>
                        <span x-show="!collapsed" x-cloak>Управление тарифами</span>
                    </a>
                </div>
            @endcan
            @can('manage-workflow-templates')
                <a href="{{ route('templates.index') }}" aria-label="Шаблоны процессов"
                   :title="collapsed ? 'Шаблоны процессов' : null" :class="collapsed ? 'justify-center' : 'px-3'"
                   class="flex items-center gap-2 rounded-lg py-2 text-sm font-medium {{ request()->routeIs('templates.*') ? 'bg-blue-50 text-blue-700' : 'text-gray-600 hover:bg-gray-100' }}">
                    <svg aria-hidden="true" class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                        <rect x="3" y="3" width="12" height="12" rx="2"/><path d="M9 18v1a2 2 0 002 2h8a2 2 0 002-2v-8a2 2 0 00-2-2h-1"/>
                    </svg>
                    <span x-show="!collapsed" x-cloak>Шаблоны процессов</span>
                </a>
            @endcan
        </nav>

        {{-- Footer --}}
        <div class="shrink-0 border-t border-gray-200 p-2">
            <div x-show="!collapsed" x-cloak class="mb-1 truncate px-3 text-xs text-gray-400">{{ auth()->user()->name }}</div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit"
                        :class="collapsed ? 'justify-center' : 'px-3'"
                        :title="collapsed ? 'Выйти' : null"
                        class="flex w-full cursor-pointer items-center gap-2 rounded-lg py-2 text-sm text-gray-600 transition hover:bg-gray-100 hover:text-gray-900">
                    <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
                    </svg>
                    <span x-show="!collapsed" x-cloak>Выйти</span>
                </button>
            </form>
        </div>
    </aside>

    {{-- Main content --}}
    <div class="flex flex-1 flex-col overflow-hidden">
        <main class="flex-1 overflow-auto">
            @if(session('success'))
                <div class="mx-6 mt-4 rounded-lg bg-green-50 px-4 py-3 text-sm text-green-700 ring-1 ring-green-200">
                    {{ session('success') }}
                </div>
            @endif
            @yield('content')
        </main>
    </div>
</div>
@else
    @yield('content')
@endif

@stack('scripts')
</body>
</html>
