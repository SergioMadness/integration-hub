const pathPattern = /^[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)*$/u;
export const validPath = path => typeof path === 'string' && new TextEncoder().encode(path).length <= 255 && pathPattern.test(path);

export function mappingRows(mapping) {
    return Object.entries(mapping ?? {}).flatMap(([path, targets]) => {
        const [source, ...parts] = path.split('.');
        const list = Array.isArray(targets) ? targets : [targets];
        if (!list.length) { return [{source, field:parts.join('.'), mode:'skip', target:''}]; }
        return list.map(target => ({source, field:parts.join('.'), mode:target === '' ? 'root' : 'field', target}));
    });
}

export function buildMapping(rows) {
    const bySource = new Map();
    for (const [index, row] of rows.entries()) {
        const path = row.field.trim() ? row.source + '.' + row.field.trim() : row.source;
        const target = row.mode === 'field' ? row.target.trim() : '';
        if (!validPath(path) || (row.mode === 'field' && !validPath(target))) {
            throw new Error('Строка ' + (index + 1) + '. Укажите корректные имена полей. Вложенные поля разделяются точкой.');
        }
        const targets = bySource.get(path) ?? [];
        if (bySource.has(path) && (targets.includes(target) || row.mode === 'skip' || !targets.length)) {
            throw new Error('Строка ' + (index + 1) + '. Это сопоставление уже задано.');
        }
        if (row.mode !== 'skip') { targets.push(target); }
        bySource.set(path, targets);
    }
    return Object.fromEntries([...bySource].map(([path, targets]) => [path, targets.length === 1 ? targets[0] : targets]));
}

export function objectPaths(value, prefix = '') {
    if (value === null || typeof value !== 'object') { return []; }
    return Object.entries(value).flatMap(([key, child]) => {
        const path = prefix ? prefix + '.' + key : key;
        if (!validPath(path)) { return []; }
        return [path, ...objectPaths(child, path)];
    });
}

export function schemaFields(fields = {}) {
    return Array.isArray(fields) ? fields.map(String) : Object.keys(fields);
}

