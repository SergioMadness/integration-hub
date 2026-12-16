import { CanvasNavigation } from './CanvasNavigation.js';
import { connectionPaths, layoutNodes } from './layout.js';

const svgNamespace = 'http://www.w3.org/2000/svg';
let editorSequence = 0;

export class FlowEditor {
    nodes = new Map();
    nodeStatistics = null;
    selectedNodeId = null;
    connectingFrom = null;
    subsystems = [];

    constructor(canvas, svg, {onSelectionChange, parent, controls, onChange}) {
        this.root = parent ?? this;
        this.activeEditor = this;
        this.scope = parent ? 'child-' + ++editorSequence + '-' : '';
        this.events = new AbortController();
        this.onChange = onChange;
        this.canvas = canvas;
        this.svg = svg;
        this.onSelectionChange = onSelectionChange;
        const surface = canvas.parentElement;
        this.conditionBadges = document.createElement('div');
        this.conditionBadges.className = 'pointer-events-none absolute inset-0';
        canvas.append(this.conditionBadges);
        this.conditionPreview = document.createElement('div');
        this.conditionPreview.id = this.scope + 'workflow-condition-preview';
        this.conditionPreview.className = 'wf-condition-preview';
        this.conditionPreview.setAttribute('role', 'tooltip');
        this.conditionPreview.hidden = true;
        this.conditionPreview.addEventListener('mouseenter', () => clearTimeout(this.previewTimeout));
        this.conditionPreview.addEventListener('mouseleave', () => this.leaveConditionPreview());
        document.body.append(this.conditionPreview);
        this.navigation = new CanvasNavigation(canvas, controls ?? document.getElementById('workflow-minimap').parentElement);
        window.addEventListener('scroll', () => this.positionConditionPreview(), {capture:true, passive:true, signal:this.events.signal});
        window.addEventListener('resize', () => this.positionConditionPreview(), {signal:this.events.signal});
        this.bindPanning(surface);
        surface.addEventListener('dragover', e => e.preventDefault());
        surface.addEventListener('drop', e => {
            e.preventDefault();
            e.stopPropagation();
            if (this.root.canvas.hasAttribute('data-testing')) { return; }
            const type = e.dataTransfer.getData('subsystem_id');
            const rect = canvas.getBoundingClientRect();
            const {screenScale: scale, minX, minY} = this.navigation;
            this.addNode(type, Math.max(minX, (e.clientX - rect.left) / scale - 80), Math.max(minY, (e.clientY - rect.top) / scale - 20));
        });
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && this.root.activeEditor === this) {
                this.hideConditionPreview();
                this.cancelConnecting();
            }
        }, {signal:this.events.signal});
    }
    destroy() {
        this.events.abort();
        this.navigation.observer.disconnect();
        this.hideConditionPreview();
        this.conditionPreview.remove();
        if (this.root.activeEditor === this) { this.root.selectNode(null); }
    }
    activate() {
        const previous = this.root.activeEditor;
        if (previous === this) { return; }
        previous.cancelConnecting();
        previous.element(previous.selectedNodeId)?.classList.remove('is-selected');
        previous.selectedNodeId = null;
        previous.canvas.closest('.wf-diagram')?.classList.remove('is-editing');
        this.root.activeEditor = this;
        this.canvas.closest('.wf-diagram')?.classList.add('is-editing');
        this.onSelectionChange(null, this);
    }
    bindPanning(surface) {
        const viewport = surface.parentElement;
        const isBackground = target => target === surface || target === this.canvas || target === this.svg;
        let dragged = false;

        surface.addEventListener('pointerdown', event => {
            dragged = false;
            if (event.pointerType !== 'mouse' || event.button !== 0 || !isBackground(event.target)) { return; }
            const {pointerId, clientX, clientY} = event;
            const {scrollLeft, scrollTop} = viewport;
            surface.setPointerCapture(pointerId);
            const move = pointer => {
                if (pointer.pointerId !== pointerId) { return; }
                const dx = pointer.clientX - clientX, dy = pointer.clientY - clientY;
                if (!dragged && Math.hypot(dx, dy) < 4) { return; }
                dragged = true;
                surface.classList.add('is-panning');
                viewport.scrollTo(scrollLeft - dx / this.navigation.outerScale, scrollTop - dy / this.navigation.outerScale);
            };
            surface.addEventListener('pointermove', move);
            const finish = pointer => {
                if (pointer.pointerId !== pointerId) { return; }
                surface.removeEventListener('pointermove', move);
                surface.removeEventListener('lostpointercapture', finish);
                surface.classList.remove('is-panning');
            };
            surface.addEventListener('lostpointercapture', finish);
        });
        surface.addEventListener('click', event => {
            if (isBackground(event.target) && !dragged) {
                this.cancelConnecting();
                this.selectNode(null);
            }
        });
    }
    setSubsystems(subsystems) { this.subsystems = subsystems; }
    status(text) { document.getElementById('editor-status').textContent = text; }
    element(id) { return id == null ? null : document.getElementById(this.scope + 'node-' + id); }
    focusNode(id) {
        const element = this.element(id);
        if (!element) { return; }
        this.selectNode(id);
        if (element.classList.contains('wf-expanded')) {
            const view = this.navigation.viewport;
            const scale = Math.min((view.clientWidth - 32) / element.offsetWidth, (view.clientHeight - 32) / element.offsetHeight);
            if (scale > 0 && this.navigation.scale > scale) { this.navigation.zoomAt(scale); }
        }
        this.navigation.centerOn({x: element.offsetLeft + element.offsetWidth / 2, y: element.offsetTop + element.offsetHeight / 2});
    }

    importData(data) {
        this.subflows?.clear();
        this.nodes.clear();
        this.canvas.querySelectorAll(':scope > .node').forEach(el => el.remove());
        for (const [id, source] of Object.entries(data ?? {})) {
            const position = source._ui;
            this.nodes.set(id, {
                id, subsystem: source.subsystem ?? id,
                next: Array.isArray(source.next) ? [...source.next] : [], prev: [],
                condition: Array.isArray(source.condition) ? source.condition : [],
                _process_options: {...source._process_options},
                _mapping: source._mapping ?? {},
                _ui: position && Number.isFinite(position.x) && Number.isFinite(position.y)
                    ? position : { ...position, x: 48 + this.nodes.size * 232, y: 84 },
            });
        }
        this.nodes.forEach(node => {
            node.next.forEach(id => this.nodes.get(id)?.prev.push(node.id));
            this.renderNode(node);
        });
        if (this.subflows?.views.size) { this.subflows.makeRoom(); }
        this.renderConnections();
    }
    exportData() { return Object.fromEntries(this.nodes); }
    addNode(type, x, y) {
        const iteration = type === 'iteration';
        const subsystem = iteration ? 'run-workflow' : type;
        if (!this.subsystems.some(s => s.id === subsystem)) { return; }
        const base = type.replace(/[^a-z0-9_-]/gi, '-');
        let id = base, counter = 1;
        while (this.nodes.has(id)) { id = base + '-' + counter++; }
        const node = {id, subsystem, next: [], prev: [], condition: [], _process_options: iteration ? {for_each:true} : {}, _mapping: {}, _ui: {x: x ?? 0, y: y ?? 0}};
        this.nodes.set(id, node);
        this.renderNode(node);
        if (x === undefined && y === undefined) {
            const element = this.element(id);
            const point = this.visibleNodePosition(element);
            this.position(id, point.x, point.y);
            element.dataset.autoplace = 'yes';
        }
        this.renderConnections();
        this.selectNode(id);
        document.dispatchEvent(new Event('flow:added'));
        return id;
    }
    visibleNodePosition(element) {
        const {viewport, map} = this.navigation;
        const board = viewport.getBoundingClientRect();
        const left = board.left + viewport.clientLeft, top = board.top + viewport.clientTop;
        const {width, height} = element.getBoundingClientRect();
        const lastX = left + Math.max(0, viewport.clientWidth - width);
        const lastY = top + Math.max(0, viewport.clientHeight - height);
        const centerX = (left + lastX) / 2, centerY = (top + lastY) / 2;
        const occupied = [map?.parentElement, ...this.canvas.querySelectorAll(':scope > .wf-node')]
            .filter(node => node && node !== element).map(node => node.getBoundingClientRect());
        const gap = 16;
        const isFree = (x, y) => !occupied.some(rect =>
            x < rect.right + gap && x + width + gap > rect.left &&
            y < rect.bottom + gap && y + height + gap > rect.top
        );
        const worldAt = (x, y) => this.navigation.worldAt((x - left) / this.navigation.outerScale, (y - top) / this.navigation.outerScale);
        if (isFree(centerX, centerY)) { return worldAt(centerX, centerY); }
        for (let y = top; y <= lastY; y += height + gap) {
            for (let x = left; x <= lastX; x += width + gap) {
                if (isFree(x, y)) { return worldAt(x, y); }
            }
        }
        if (!map && this.navigation.bounds) { return {x:this.navigation.bounds.right + 80, y:this.navigation.bounds.top}; }
        return worldAt(centerX, centerY);
    }
    removeNode(id) {
        this.subflows?.detach(id);
        const node = this.nodes.get(id);
        for (const from of [...node.prev]) { this.disconnectNodes(from, id); }
        for (const to of [...node.next]) { this.disconnectNodes(id, to); }
        this.nodes.delete(id);
        this.element(id)?.remove();
        if (node.subsystem === 'run-workflow') { this.subflows?.makeRoom(); }
        this.cancelConnecting();
        this.selectNode(null);
        this.renderConnections();
    }
    selectNode(id) {
        this.activate();
        this.element(this.selectedNodeId)?.classList.remove('is-selected');
        this.selectedNodeId = id;
        this.element(id)?.classList.add('is-selected');
        this.onSelectionChange(this.nodes.get(id) ?? null, this);
    }
    updateNode(id, patch) {
        const node = Object.assign(this.nodes.get(id), patch);
        if (node.subsystem === 'run-workflow' && patch._process_options) {
            this.updateNodeTitle(node);
            this.renderConnections();
        }
        this.onChange?.();
    }
    inputNode() {
        const roots = [...this.nodes.values()].filter(node => !node.prev.length);
        return roots.find(node => node.subsystem === 'start') ?? (roots.length === 1 ? roots[0] : null);
    }
    cancelConnecting() {
        this.element(this.connectingFrom)?.classList.remove('is-connecting');
        this.connectingFrom = null;
        this.canvas.classList.remove('cursor-crosshair');
        this.status('Выберите блок для настройки или нажмите на переход.');
    }
    startConnecting(id) {
        this.activate();
        const previous = this.connectingFrom;
        this.cancelConnecting();
        if (previous === id) { return; }
        this.connectingFrom = id;
        this.element(id).classList.add('is-connecting');
        this.canvas.classList.add('cursor-crosshair');
        this.status('Выберите следующий блок. Esc отменяет соединение.');
    }
    ancestors(id) {
        const visited = new Set();
        const queue = [id];
        while (queue.length) {
            const current = queue.pop();
            if (visited.has(current)) { continue; }
            visited.add(current);
            queue.push(...(this.nodes.get(current)?.prev ?? []));
        }
        return visited;
    }
    availablePaths(id) {
        const paths = new Set(['original.type']);
        this.ancestors(id).forEach(ancestor => {
            const node = this.nodes.get(ancestor);
            const fields = this.subsystems.find(s => s.id === node.subsystem)?.out_fields ?? {};
            if (node.subsystem === 'run-workflow' && node._process_options.for_each) { paths.add(ancestor + '.results'); }
            Object.entries(fields).forEach(([key, label]) => paths.add(ancestor + '.' + (Array.isArray(fields) ? label : key)));
            Object.keys(node._process_options.map ?? {}).forEach(key => paths.add(ancestor + '.' + key));
        });
        return [...paths];
    }
    connectNodes(from, to) {
        this.cancelConnecting();
        if (this.ancestors(from).has(to)) { this.status('Эта связь создаст цикл. Выберите другой блок.'); return; }
        const source = this.nodes.get(from);
        const existing = source.next.includes(to);
        if (!existing) {
            source.next.push(to);
            this.nodes.get(to).prev.push(from);
            this.renderConnections();
        }
        document.dispatchEvent(new CustomEvent('flow:connection-' + (existing ? 'clicked' : 'created'), {detail: {from, to}}));
    }
    disconnectNodes(from, to) {
        const node = this.nodes.get(from);
        node.next = node.next.filter(id => id !== to);
        node.condition = node.condition.filter(rule => !rule.result?.includes(to));
        const target = this.nodes.get(to);
        if (target) { target.prev = target.prev.filter(id => id !== from); }
        this.renderConnections();
        this.selectNode(this.selectedNodeId);
    }
    getConnectionCondition(from, to) { return this.nodes.get(from)?.condition.find(rule => rule.result?.includes(to)); }
    promoteCondition(from, to) {
        const node = this.nodes.get(from);
        const index = node.condition.findIndex(rule => rule.result?.includes(to));
        if (index < 1) { return; }
        const [rule] = node.condition.splice(index, 1);
        node.condition.splice(index - 1, 0, rule);
        const ordered = node.condition.map(item => item.result[0]);
        node.next = [...ordered, ...node.next.filter(id => !ordered.includes(id))];
        this.renderConnections();
        this.selectNode(from);
    }
    setConnectionCondition(from, to, rule) {
        const node = this.nodes.get(from);
        const rules = new Map(node.condition.map(item => [item.result?.[0], item]));
        if (rule) { rules.set(to, {...rule, result: [to]}); }
        else { rules.delete(to); }
        node.condition = [...rules.values()];
        if (this.element(to).dataset.autoplace && this.nodes.get(to).prev.length === 1) {
            const source = this.element(from);
            this.position(to, source.offsetLeft + source.offsetWidth + 144, source.offsetTop + (node.next.indexOf(to) * 156));
            delete this.element(to).dataset.autoplace;
            if (this.subflows?.views.size) { this.subflows.makeRoom(); }
        }
        this.renderConnections();
        this.selectNode(this.selectedNodeId);
    }
    position(id, x, y) {
        Object.assign(this.nodes.get(id)._ui, {x,y});
        this.element(id).style.left = x + 'px';
        this.element(id).style.top = y + 'px';
    }
    nodeBoxes() {
        return Array.from(this.nodes.values(), ({id, next}) => {
            const el = this.element(id);
            return {id, next, x:el.offsetLeft, y:el.offsetTop, width:el.offsetWidth, height:el.offsetHeight};
        });
    }
    arrange() {
        if (!this.nodes.size || this.canvas.hasAttribute('data-testing')) { return; }
        const positions = layoutNodes(this.nodeBoxes());
        if (!positions) {
            this.status('Удалите циклические связи, чтобы упорядочить блоки.');
            return;
        }
        this.cancelConnecting();
        for (const [id, {x, y}] of positions) {
            this.position(id, x, y);
            delete this.element(id).dataset.autoplace;
        }
        this.renderConnections();
        const focus = this.element(this.selectedNodeId) ?? this.element(this.inputNode()?.id ?? positions.keys().next().value);
        this.navigation.fit({x:focus.offsetLeft + focus.offsetWidth / 2, y:focus.offsetTop + focus.offsetHeight / 2});
    }
    edgeLabel(from, to) {
        const rule = this.getConnectionCondition(from, to);
        if (!rule) { return this.nodes.get(from).next.length > 1 ? 'Иначе' : 'Далее'; }
        if (rule.operation === 'on-error') { return 'При ошибке'; }
        if (rule.operation === 'empty') { return rule.field + ' пусто'; }
        if (rule.operation === '!|empty') { return rule.field + ' заполнено'; }
        const value = Array.isArray(rule.value1) ? rule.value1.join(', ') : rule.value1;
        return [rule.field, rule.operation === 'in' ? 'в списке' : rule.operation, value === '' ? '""' : value].join(' ');
    }

    showConditionPreview(badge, label) {
        this.hideConditionPreview();
        const preview = this.conditionPreview;
        preview.textContent = label;
        preview.hidden = false;
        badge.setAttribute('aria-describedby', preview.id);
        this.previewBadge = badge;
        this.positionConditionPreview();
    }

    positionConditionPreview() {
        if (!this.previewBadge) { return; }
        const preview = this.conditionPreview;
        const anchor = this.previewBadge.getBoundingClientRect();
        const board = this.navigation.viewport.getBoundingClientRect();
        if (anchor.bottom <= board.top || anchor.top >= board.bottom || anchor.right <= board.left || anchor.left >= board.right) {
            this.hideConditionPreview();
            return;
        }
        const gap = 8;
        const above = anchor.top - gap * 2;
        const below = document.documentElement.clientHeight - anchor.bottom - gap * 2;
        const placeAbove = preview.scrollHeight <= above || above >= below;
        preview.style.maxHeight = Math.max(0, placeAbove ? above : below) + 'px';
        const left = anchor.left + (anchor.width - preview.offsetWidth) / 2;
        preview.style.left = Math.max(gap, Math.min(left, document.documentElement.clientWidth - preview.offsetWidth - gap)) + 'px';
        preview.style.top = (placeAbove ? anchor.top - preview.offsetHeight - gap : anchor.bottom + gap) + 'px';
    }

    leaveConditionPreview() {
        if (!this.previewBadge?.matches(':focus-visible')) {
            this.previewTimeout = setTimeout(() => this.hideConditionPreview(), 150);
        }
    }

    hideConditionPreview() {
        clearTimeout(this.previewTimeout);
        this.conditionPreview.hidden = true;
        this.previewBadge?.removeAttribute('aria-describedby');
        this.previewBadge = null;
    }

    addConditionBadge(x, y, from, to, label, openConnection) {
        const badge = document.createElement('button');
        badge.type = 'button';
        badge.className = 'wf-condition-badge';
        badge.textContent = 'if';
        badge.style.left = x + 'px';
        badge.style.top = y + 'px';
        badge.setAttribute('aria-label', 'Редактировать условие перехода ' + from + ' → ' + to);
        badge.setAttribute('aria-haspopup', 'dialog');
        const show = () => this.showConditionPreview(badge, label);
        badge.addEventListener('mouseenter', show);
        badge.addEventListener('focus', show);
        badge.addEventListener('mouseleave', () => this.leaveConditionPreview());
        badge.addEventListener('blur', () => this.hideConditionPreview());
        badge.addEventListener('click', openConnection);
        this.conditionBadges.append(badge);
    }
    setNodeStatistics(statistics) {
        this.nodeStatistics = statistics;
        for (const id of this.nodes.keys()) {
            this.updateNodeStatistics(this.element(id), id);
        }
    }
    updateNodeStatistics(element, id) {
        const counts = this.nodeStatistics?.[id];
        for (const field of element.querySelectorAll(':scope > .wf-node-stats [data-count]')) {
            const count = counts?.[field.dataset.count] ?? 0;
            field.textContent = this.nodeStatistics === null ? '—' : count.toLocaleString('ru');
            field.classList.toggle('text-rose-700', field.dataset.count === 'errors' && count > 0);
        }
    }
    nodeTitle(node) {
        if (node._ui.label) { return node._ui.label; }
        const operation = this.subsystems.find(s => s.id === node.subsystem);
        if (node.subsystem === 'run-workflow') {
            const options = node._process_options;
            return operation?.options.flow_id?.choices[options.flow_id] || (options.for_each ? 'Итерация' : 'Подпроцесс');
        }
        return operation?.name ?? node.subsystem;
    }
    updateNodeTitle(node, el = this.element(node.id)) {
        const operation = this.subsystems.find(s => s.id === node.subsystem);
        const linked = node.subsystem === 'run-workflow' && (node._ui.label || node._process_options.flow_id);
        const caption = linked ? (node._process_options.for_each ? 'Итерация' : 'Подпроцесс') : operation?.module.name;
        el.querySelector('.wf-node-module').textContent = node._ui.importReview ? 'Требует настройки' : (caption ?? 'Модуль недоступен');
        el.querySelector('strong').textContent = this.nodeTitle(node);
        if (el.isConnected) { this.subflows?.sync(node, el); }
    }
    renderNode(node) {
        const el = document.createElement('div');
        el.id = this.scope + 'node-' + node.id;
        el.tabIndex = 0;
        el.className = 'node wf-node absolute wrap-anywhere';
        el.dataset.kind = ['start','condition'].includes(node.subsystem) ? node.subsystem : 'action';
        el.innerHTML = `<span class="wf-node-module"></span>
            <div class="wf-node-header"><strong></strong><button type="button" class="node-del" aria-label="Удалить блок">×</button></div>
            <div class="flex items-center justify-between gap-1"><small></small><button type="button" class="node-connect shrink-0">Связать →</button></div>
            <dl class="wf-node-stats">
                <div title="Запуски, которые сейчас выполняют этот шаг"><dt>Сейчас</dt><dd data-count="active"></dd></div>
                <div title="Вошли в узел сегодня по вашему местному времени"><dt>Сегодня</dt><dd data-count="today"></dd></div>
                <div title="Вошли в узел за всё время"><dt>Всего</dt><dd data-count="total"></dd></div>
                <div title="Запуски, завершившиеся ошибкой в этом блоке за всё время"><dt>Ошибки</dt><dd data-count="errors"></dd></div>
            </dl>`;
        this.updateNodeTitle(node, el);
        el.querySelector('small').textContent = node.id;
        this.updateNodeStatistics(el, node.id);
        el.style.left = node._ui.x + 'px';
        el.style.top = node._ui.y + 'px';
        const activate = () => this.connectingFrom ? this.connectNodes(this.connectingFrom, node.id) : this.selectNode(node.id);
        el.addEventListener('click', e => { if (!e.target.closest('button')) { activate(); } });
        el.addEventListener('keydown', e => {
            if (e.target === el && ['Enter', ' '].includes(e.key)) { e.preventDefault(); activate(); }
        });
        el.querySelector('.node-del').addEventListener('click', () => {
            if (this.subflows?.canDetach(node.id) !== false && window.confirm('Удалить блок «' + node.id + '»?')) { this.removeNode(node.id); }
        });
        el.querySelector('.node-connect').addEventListener('click', () => this.startConnecting(node.id));
        el.addEventListener('pointerdown', event => this.startNodeDrag(event, node));
        this.canvas.append(el);
        this.subflows?.sync(node, el);
    }

    startNodeDrag(event, node) {
        if (!event.isPrimary || event.button !== 0 || event.target.closest('button') || this.connectingFrom || this.canvas.hasAttribute('data-testing')) { return; }
        const el = event.currentTarget;
        const rect = el.getBoundingClientRect();
        const grabX = (event.clientX - rect.left) / this.navigation.screenScale;
        const grabY = (event.clientY - rect.top) / this.navigation.screenScale;
        let pointer = event;
        let frame = null;
        let lastTime;

        const place = (point, elapsedSeconds) => {
            const {x, y, atEdge} = this.navigation.dragPoint(point.clientX, point.clientY, elapsedSeconds);
            this.position(node.id, x - grabX, y - grabY);
            this.renderConnections();
            return atEdge;
        };
        const tick = time => {
            frame = null;
            if (!el.isConnected) { return; }
            const elapsed = Math.min(50, Math.max(0, time - lastTime)) / 1000;
            lastTime = time;
            if (place(pointer, elapsed)) { frame = requestAnimationFrame(tick); }
        };
        const move = next => {
            if (next.pointerId !== event.pointerId || (next.clientX === pointer.clientX && next.clientY === pointer.clientY)) { return; }
            pointer = next;
            delete el.dataset.autoplace;
            if (frame === null) {
                lastTime = performance.now();
                frame = requestAnimationFrame(tick);
            }
        };
        const finish = end => {
            if (end.pointerId !== event.pointerId) { return; }
            cancelAnimationFrame(frame);
            if (end.type === 'pointerup' && pointer !== event) { place(end, 0); }
            el.removeEventListener('pointermove', move);
            el.removeEventListener('pointerup', finish);
            el.removeEventListener('pointercancel', finish);
            el.removeEventListener('lostpointercapture', finish);
        };
        el.setPointerCapture(event.pointerId);
        el.addEventListener('pointermove', move);
        el.addEventListener('pointerup', finish);
        el.addEventListener('pointercancel', finish);
        el.addEventListener('lostpointercapture', finish);
    }

    renderConnections() {
        this.hideConditionPreview();
        this.conditionBadges.replaceChildren();
        let width = 800, height = 600;
        const elements = this.canvas.querySelectorAll(':scope > .wf-node');
        const boxes = this.nodeBoxes();
        for (const box of boxes) {
            width = Math.max(width, box.x + box.width + 64);
            height = Math.max(height, box.y + box.height + 64);
        }
        this.canvas.style.width = width + 'px';
        this.canvas.style.height = height + 'px';
        this.svg.setAttribute('width', width);
        this.svg.setAttribute('height', height);
        const marker = this.scope + 'edge-tip';
        this.svg.innerHTML = '<defs><marker id="' + marker + '" markerWidth="7" markerHeight="7" refX="6" refY="3" orient="auto"><path d="M0 0 L6 3 L0 6" fill="none" stroke="#64748b"/></marker></defs>';
        const make = (tag, attributes) => {
            const el = document.createElementNS(svgNamespace, tag);
            Object.entries(attributes).forEach(([key,val]) => el.setAttribute(key, val));
            return el;
        };
        const paths = [];
        for (const {from, to, d, labelX, labelY} of connectionPaths(boxes)) {
            paths.push(d);
            const group = make('g', {class:'wf-edge'});
            const conditional = this.getConnectionCondition(from, to);
            const line = make('path', {d,fill:'none',stroke:conditional ? '#6366f1' : '#94a3b8','stroke-width':2,'marker-end':'url(#' + marker + ')'});
            const hit = make('path', {d,fill:'none',stroke:'transparent','stroke-width':14,'pointer-events':'stroke'});
            const label = this.edgeLabel(from, to);
            const title = make('title', {});
            title.textContent = label;
            group.append(title,line,hit);
            const openConnection = () => {
                if (this.canvas.hasAttribute('data-testing')) { return; }
                this.activate();
                this.hideConditionPreview();
                document.dispatchEvent(new CustomEvent('flow:connection-clicked', {detail:{from, to}}));
            };
            if (conditional) {
                this.addConditionBadge(labelX, labelY, from, to, label, openConnection);
            } else if (this.nodes.get(from).next.length > 1) {
                const caption = make('text', {x:labelX,y:labelY-6,'text-anchor':'middle','pointer-events':'all'});
                caption.textContent = label;
                group.append(caption);
            }
            group.addEventListener('click', openConnection);
            this.svg.append(group);
        }
        this.navigation.renderGraph(elements, paths, paths.length ? this.svg.getBBox() : null);
        this.onChange?.();
    }
    highlight(steps) {
        this.canvas.querySelectorAll(':scope > [data-run]').forEach(el => delete el.dataset.run);
        for (const step of steps) {
            const el = this.element(step.id);
            if (el) { el.dataset.run = step.error ? 'failed' : 'success'; }
        }
    }
}

