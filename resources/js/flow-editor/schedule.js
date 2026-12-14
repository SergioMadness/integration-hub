// Only offer intervals that repeat evenly across hour and day boundaries.
const minutes = [1, 2, 3, 4, 5, 6, 10, 12, 15, 20, 30];
const hours = [1, 2, 3, 4, 6, 8, 12];
const weekdays = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
const pad = number => String(number).padStart(2, '0');

function step(field, choices) {
    if (field === '*') { return 1; }
    return choices.find(n => field === '*/' + n);
}

export function readSchedule(expression) {
    const state = {
        mode:'daily', time:'09:00', days:[1, 2, 3, 4, 5], monthDay:'1',
        minutes:15, hours:1, minute:0, custom:expression,
    };
    if (!expression) { return state; }
    const fields = expression.trim().split(/\s+/);
    const [minute, hour, date, month, day] = fields;
    const custom = {...state, mode:'custom'};
    if (fields.length !== 5 || month !== '*') { return custom; }
    const everyDay = date === '*' && day === '*';
    if (everyDay && hour === '*' && step(minute, minutes)) {
        return {...state, mode:'minutes', minutes:step(minute, minutes)};
    }
    if (!/^\d{1,2}$/.test(minute) || Number(minute) > 59) { return custom; }
    if (everyDay && step(hour, hours)) {
        return {...state, mode:'hours', hours:step(hour, hours), minute:Number(minute)};
    }
    if (!/^\d{1,2}$/.test(hour) || Number(hour) > 23) { return custom; }
    state.time = pad(hour) + ':' + pad(minute);
    if (everyDay) { return state; }
    if (day === '*' && (date === 'L' || /^(0?[1-9]|[12]\d|3[01])$/.test(date))) {
        return {...state, mode:'monthly', monthDay:date === 'L' ? date : String(Number(date))};
    }
    if (date === '*') {
        const list = ['1-5', 'MON-FRI'].includes(day.toUpperCase()) ? '1,2,3,4,5' : day;
        if (/^[0-7](,[0-7])*$/.test(list)) {
            const days = [...new Set(list.split(',').map(d => Number(d) || 7))].sort();
            return {...state, mode:'weekly', days};
        }
    }
    return custom;
}

export function scheduleCron(state) {
    const interval = n => n === 1 ? '*' : '*/' + n;
    if (state.mode === 'custom') { return state.custom.trim(); }
    if (state.mode === 'minutes') { return interval(state.minutes) + ' * * * *'; }
    if (state.mode === 'hours') { return state.minute + ' ' + interval(state.hours) + ' * * *'; }
    if (!state.time) { return ''; }
    const [hour, minute] = state.time.split(':').map(Number);
    if (state.mode === 'weekly' && !state.days.length) { return ''; }
    const days = state.mode === 'weekly' ? state.days.join(',') : '*';
    const date = state.mode === 'monthly' ? state.monthDay : '*';
    return [minute, hour, date, '*', days === '1,2,3,4,5' ? '1-5' : days].join(' ');
}

function intervalLabel(n, unit) {
    if (unit === 'minutes') {
        if (n === 1) { return 'Каждую минуту'; }
        return 'Каждые ' + n + (n < 5 ? ' минуты' : ' минут');
    }
    if (n === 1) { return 'Каждый час'; }
    return 'Каждые ' + n + (n < 5 ? ' часа' : ' часов');
}

export function scheduleLabel(expression) {
    if (!expression) { return 'Не настроен'; }
    const state = readSchedule(expression);
    const time = ' в ' + state.time;
    switch (state.mode) {
        case 'minutes': return intervalLabel(state.minutes, 'minutes');
        case 'hours': return intervalLabel(state.hours, 'hours') + ' с 00:' + pad(state.minute);
        case 'daily': return 'Каждый день' + time;
        case 'weekly': {
            const days = state.days.join(',');
            if (days === '1,2,3,4,5') { return 'По будням' + time; }
            if (days === '6,7') { return 'По выходным' + time; }
            if (state.days.length === 7) { return 'Каждый день' + time; }
            return state.days.map(day => weekdays[day - 1]).join(', ') + time;
        }
        case 'monthly': return (state.monthDay === 'L' ? 'В последний день месяца' : state.monthDay + '-го числа каждого месяца') + time;
        default: return 'Своё расписание';
    }
}

export function workflowSchedule() {
    let timer;
    return {
        minutes, hours, weekdays, intervalLabel, pad, scheduleLabel,
        savedCron:'', savedZone:'', draft:readSchedule(''), zone:'',
        editing:false, preview:[], error:'', loading:false, unavailable:false,

        init() {
            const fields = this.$el.closest('form').elements;
            this.savedCron = fields.schedule_cron.value;
            this.savedZone = fields.schedule_timezone.value;
            this.$watch('previewKey', () => this.refreshPreview());
            if (this.$el.hasAttribute('data-invalid')) { this.$nextTick(() => this.open()); }
        },
        get cron() { return scheduleCron(this.draft); },
        get previewKey() { return this.editing ? this.draft.mode + ' ' + this.zone + ' ' + this.cron : ''; },
        open() {
            this.draft = readSchedule(this.savedCron);
            const local = Intl.DateTimeFormat().resolvedOptions().timeZone;
            const supported = Array.from(this.$refs.zone.options).some(option => option.value === local);
            this.zone = this.savedZone || (supported ? local : 'UTC');
            this.editing = true;
            this.$refs.dialog.showModal();
        },
        changeMode(mode) {
            if (mode === 'custom' && readSchedule(this.draft.custom).mode !== 'custom') {
                this.draft.custom = this.cron;
            }
            this.draft.mode = mode;
        },
        toggleDay(day) {
            const selected = this.draft.days;
            this.draft.days = selected.includes(day) ? selected.filter(d => d !== day) : [...selected, day].sort();
        },
        apply() {
            if (!this.cron || this.error || this.loading) { return; }
            this.savedCron = this.cron;
            this.savedZone = this.zone;
            this.$refs.dialog.close();
        },
        disable() {
            this.savedCron = '';
            this.savedZone = '';
            this.$refs.dialog.close();
        },
        refreshPreview() {
            clearTimeout(timer);
            this.error = '';
            this.preview = [];
            this.unavailable = false;
            this.loading = false;
            if (!this.editing) { return; }
            if (!this.cron) {
                this.error = this.draft.mode === 'custom' ? 'Введите выражение cron.'
                    : !this.draft.time ? 'Укажите время запуска.' : 'Выберите хотя бы один день недели.';
                return;
            }
            this.loading = true;
            const key = this.previewKey;
            timer = setTimeout(async () => {
                try {
                    const response = await fetch(this.$root.dataset.preview, {
                        method:'POST',
                        headers:{Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN':this.$el.closest('form').elements._token.value},
                        body:JSON.stringify({schedule_cron:this.cron, schedule_timezone:this.zone}),
                    });
                    const data = await response.json();
                    if (this.previewKey !== key) { return; }
                    if (response.status === 422) {
                        this.error = data.message;
                    } else if (response.ok && data.length) {
                        this.preview = data;
                    } else {
                        this.unavailable = true;
                    }
                } catch {
                    if (this.previewKey === key) { this.unavailable = true; }
                } finally {
                    if (this.previewKey === key) { this.loading = false; }
                }
            }, 220);
        },
    };
}
