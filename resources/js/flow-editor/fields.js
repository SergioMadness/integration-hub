const typeNames = {
    string: 'Текст', number: 'Число', boolean: 'Да / нет',
    object: 'Объект', array: 'Список', null: 'Null',
};

function typeOf(value) {
    if (value === null) { return 'null'; }
    return Array.isArray(value) ? 'array' : typeof value;
}

function element(tag, classes = '', text = '') {
    const el = document.createElement(tag);
    el.className = classes;
    el.textContent = text;
    return el;
}

function input(label, value = '') {
    const control = element('input', 'wf-input');
    control.autocomplete = 'off';
    control.setAttribute('aria-label', label);
    control.placeholder = label;
    control.value = value;
    return control;
}

function select(label, choices, value) {
    const control = element('select', 'wf-input');
    control.autocomplete = 'off';
    control.setAttribute('aria-label', label);
    for (const [key, name] of Object.entries(choices)) { control.add(new Option(name, key)); }
    control.value = value;
    return control;
}

function invalid(control, message) {
    control.focus();
    throw new Error(message);
}

function collection(host, type, initial, layout = {}) {
    const list = element('div', 'wf-field-list');
    const add = element('button', 'wf-field-add', layout.addLabel ?? (type === 'array' ? '+ Элемент' : '+ Поле'));
    add.type = 'button';
    host.append(list, add);
    const entries = [];
    function addRow(key, value) {
        const row = element('div', 'wf-field-row');
        const line = element('div', 'wf-field-line');
        const nested = element('div');
        const entry = {key: null, read: null};
        if (type === 'object') {
            entry.key = input(layout.keyLabel ?? 'Имя поля', key);
            line.append(entry.key);
        }
        const remove = element('button', 'wf-field-remove', '×');
        remove.type = 'button';
        remove.setAttribute('aria-label', 'Удалить поле');
        const content = element('div', 'wf-field-value');
        const fixedObject = layout.replacements && (value === undefined || typeOf(value) === 'object');
        const initialValue = value === undefined ? (fixedObject ? {} : '') : value;
        const kind = select('Тип значения', typeNames, typeOf(initialValue));
        let activeType = kind.value;
        const drafts = new Map();
        if (!fixedObject) { line.append(kind); }
        line.append(content, remove);
        row.append(line, nested);
        list.append(row);
        entries.push(entry);

        function showValue(current) {
            content.replaceChildren();
            nested.replaceChildren();
            switch (kind.value) {
            case 'object':
            case 'array':
                nested.className = 'wf-field-children';
                entry.read = collection(nested, kind.value, current ?? {}, fixedObject
                    ? {keyLabel:'Исходное значение', addLabel:'+ Замена', valueLabel:'Новое значение', allowEmptyKey:true} : {});
                break;
            case 'null':
                nested.className = '';
                entry.read = () => null;
                break;
            case 'boolean': {
                nested.className = '';
                const bool = select(layout.valueLabel ?? 'Значение', {true:'Да', false:'Нет'}, String(current ?? false));
                content.append(bool);
                entry.read = () => bool.value === 'true';
                break;
            }
            default: {
                nested.className = '';
                const numeric = kind.value === 'number';
                const caption = layout.valueLabel ?? 'Значение';
                const field = numeric ? input(caption) : element('textarea', 'wf-input');
                if (numeric) { field.type = 'number'; field.step = 'any'; }
                else {
                    field.autocomplete = 'off';
                    field.rows = 1;
                    field.placeholder = caption;
                    field.setAttribute('aria-label', caption);
                }
                field.value = current ?? '';
                content.append(field);
                entry.read = () => {
                    if (!numeric) { return field.value; }
                    if (!Number.isFinite(field.valueAsNumber)) { invalid(field, 'Введите число.'); }
                    return field.valueAsNumber;
                };
            }
            }
        }
        showValue(initialValue);
        kind.addEventListener('change', () => {
            let previous;
            try { previous = entry.read(); drafts.set(activeType, previous); }
            catch { /* An unfinished value can also be replaced by changing its type. */ }
            activeType = kind.value;
            let next = drafts.get(activeType);
            if (!drafts.has(activeType) && ['number','string'].includes(activeType)
                && ['number','string'].includes(typeof previous)) {
                next = activeType === 'number' && !Number.isFinite(Number(previous)) ? undefined : previous;
            }
            showValue(next);
        });
        remove.addEventListener('click', () => {
            entries.splice(entries.indexOf(entry), 1);
            row.remove();
            add.focus();
        });
        return entry.key ?? kind;
    }
    for (const [key,value] of Object.entries(initial)) { addRow(key, value); }
    add.addEventListener('click', () => addRow('', undefined).focus());
    return () => {
        if (type === 'array') { return entries.map(entry => entry.read()); }
        const fields = new Map();
        for (const entry of entries) {
            const key = entry.key.value;
            if (key === '' && !layout.allowEmptyKey) { invalid(entry.key, 'Укажите имя поля.'); }
            if (fields.has(key)) { invalid(entry.key, 'Имя поля повторяется: ' + key); }
            fields.set(key, entry.read());
        }
        return Object.fromEntries(fields);
    };
}

class WorkflowFields extends HTMLElement {
    connectedCallback() {
        if (!this.readValue) { this.setValue({}); }
    }

    setValue(value, {allowList = false, layout = {}} = {}) {
        this.replaceChildren();
        const type = allowList && Array.isArray(value) ? 'array' : 'object';
        const body = element('div');
        if (allowList) {
            const drafts = new Map();
            let activeType = type;
            const root = select('Формат параметра', {object:'Именованные поля', array:'Список значений'}, type);
            const label = element('label', 'mb-3 block text-xs font-medium', 'Формат параметра');
            label.append(root);
            this.append(label);
            root.addEventListener('change', () => {
                let current;
                try { current = this.readValue(); }
                catch (error) {
                    root.value = activeType;
                    this.dispatchEvent(new CustomEvent('field-error', {bubbles:true, detail:error.message}));
                    return;
                }
                drafts.set(activeType, current);
                activeType = root.value;
                const next = drafts.get(activeType) ?? Object.values(current);
                body.replaceChildren();
                this.readValue = collection(body, activeType, next, layout);
            });
        }
        this.append(body);
        this.readValue = collection(body, type, value ?? {}, layout);
    }
}

customElements.define('workflow-fields', WorkflowFields);

