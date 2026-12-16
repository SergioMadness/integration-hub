import { FlowEditor } from './FlowEditor.js';
import { expandedPositions } from './layout.js';

const operation = editor => editor.subsystems.find(item => item.id === 'run-workflow');

// Each caller has its own viewport. Multiple calls to one flow share a draft and a revision.
export class Subflows {
    views = new Map();
    drafts = new Map();

    constructor(root, form) {
        this.root = root;
        this.form = form;
        this.sizes = new ResizeObserver(() => {
            this.makeRoom();
            this.root.renderConnections();
        });
        // A long workflow may reference many different children far outside the visible area.
        this.visible = new IntersectionObserver(entries => {
            for (const {isIntersecting, target} of entries) {
                if (!isIntersecting) { continue; }
                this.visible.unobserve(target);
                const view = this.views.get(target.dataset.caller);
                if (view?.section === target && !view.draft.graph && !view.draft.error) { this.load(view.draft); }
            }
        }, {root:root.navigation.viewport, rootMargin:'480px'});
        window.addEventListener('beforeunload', event => {
            if (this.pending()) {
                event.preventDefault();
                event.returnValue = true;
            }
        });
    }

    pending() {
        return [...this.views.values()].find(view => view.creating || view.draft?.saving || view.draft?.dirty);
    }

    canDetach(id) {
        const view = this.views.get(id);
        if (view?.creating || view?.draft?.saving) {
            this.root.status('Дождитесь сохранения подпроцесса.');
            return false;
        }
        return !view?.draft?.dirty || view.draft.views.size > 1
            || window.confirm('Отменить несохранённые правки подпроцесса «' + view.draft.name + '»?');
    }

    clear() {
        for (const id of this.views.keys()) { this.detach(id); }
    }

    detach(id) {
        const view = this.views.get(id);
        if (!view) { return; }
        this.views.delete(id);
        this.sizes.unobserve(view.el);
        this.visible.unobserve(view.section);
        view.editor?.destroy();
        view.fold.remove();
        view.section.remove();
        view.el.classList.remove('wf-expanded');
        if (view.draft) {
            view.draft.views.delete(view);
            if (!view.draft.views.size) { this.drafts.delete(view.id); }
        }
    }

    sync(node, el) {
        if (node.subsystem !== 'run-workflow') { return; }
        const id = node._process_options.flow_id || '';
        const previous = this.views.get(node.id);
        if (previous && previous.id === id && previous.el === el) { return; }
        this.detach(node.id);
        const section = document.getElementById('workflow-diagram').content.firstElementChild.cloneNode(true);
        section.dataset.caller = node.id;
        const find = selector => section.querySelector(selector);
        const action = name => find('[data-action=' + name + ']');
        const fold = document.createElement('button');
        fold.type = 'button';
        fold.className = 'wf-diagram-fold';
        el.querySelector('.wf-node-header').before(fold);
        el.querySelector('.wf-node-stats').before(section);
        const view = {
            node, el, section, id, fold, board:find('.wf-diagram-board'), tools:find('.wf-diagram-tools'),
            state:find('[data-state]'), save:action('save'), name:action('enter'), error:find('.wf-diagram-error'),
        };
        this.views.set(node.id, view);
        this.sizes.observe(el);
        const expand = open => {
            if (!open && view.editor === this.root.activeEditor) { this.root.selectNode(node.id); }
            section.hidden = !open;
            el.classList.toggle('wf-expanded', open);
            fold.setAttribute('aria-expanded', String(open));
            fold.setAttribute('aria-label', open ? 'Свернуть подпроцесс' : 'Развернуть подпроцесс');
            fold.textContent = open ? 'Свернуть' : 'Схема';
        };
        view.show = () => {
            expand(true);
            this.makeRoom();
            this.root.renderConnections();
            view.editor?.navigation.fit();
            this.root.focusNode(node.id);
        };
        expand(true);
        fold.addEventListener('click', () => {
            if (section.hidden) { view.show(); return; }
            expand(false);
            this.makeRoom();
            this.root.renderConnections();
        });
        // Only the outer header moves the parent node or starts an outer connection.
        for (const type of ['click', 'pointerdown', 'dragover', 'drop']) {
            section.addEventListener(type, event => event.stopPropagation());
        }
        action('enter').onclick = () => view.editor ? view.editor.selectNode(null) : this.root.selectNode(node.id);
        action('arrange').onclick = () => view.editor.arrange();
        action('add').onclick = () => {
            view.editor.selectNode(null);
            document.dispatchEvent(new Event('flow:choose-block'));
        };
        view.save.onclick = () => this.save(view.draft);
        action('reload').onclick = () => {
            if (!view.draft.dirty || window.confirm('Загрузить последнюю версию подпроцесса и отменить локальные правки?')) {
                this.load(view.draft);
            }
        };
        if (id) {
            view.name.textContent = operation(this.root).options.flow_id.choices[id] ?? 'Подпроцесс';
            const draft = this.drafts.get(id) ?? {id, views:new Set()};
            this.drafts.set(id, draft);
            view.draft = draft;
            draft.views.add(view);
            if (draft.graph) { this.mount(view); }
            else { this.visible.observe(section); }
            this.refresh(draft);
        } else {
            view.name.textContent = 'Выбрать подпроцесс';
            view.save.hidden = true;
            find('.wf-diagram-create').hidden = false;
            const input = find('input');
            input.addEventListener('keydown', event => {
                if (event.key === 'Enter') { event.preventDefault(); action('create').click(); }
            });
            action('create').onclick = () => this.create(view, input, action('create'));
        }
    }

    makeRoom() {
        const boxes = this.root.nodeBoxes().map(box => {
            const {x, y} = this.root.nodes.get(box.id)._ui;
            return {...box, x, y, expanded:this.root.element(box.id).classList.contains('wf-expanded')};
        });
        for (const {id, x, y} of expandedPositions(boxes)) {
            // Leave saved positions untouched until a user moves a block.
            const element = this.root.element(id);
            element.style.left = x + 'px';
            element.style.top = y + 'px';
        }
    }

    async request(id, method = 'GET', data) {
        const url = id ? this.form.dataset.diagram.replace('FLOW_ID', encodeURIComponent(id)) : this.form.dataset.newDiagram;
        const response = await fetch(url, {
            method, headers:{Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN':this.form.elements._token.value},
            body:data ? JSON.stringify(data) : undefined,
        });
        if (response.status === 409) { throw new Error('Подпроцесс изменён в другом окне. Правки не сохранены.'); }
        if (response.status === 404) { throw new Error('Подпроцесс недоступен. Выберите другую схему в свойствах.'); }
        if (response.status === 422) {
            const result = await response.json();
            throw new Error(Object.values(result.errors ?? {}).flat()[0] || result.message);
        }
        if (!response.ok || response.redirected) { throw new Error('Не удалось открыть или сохранить подпроцесс. Проверьте доступ.'); }
        return response.json();
    }

    async create(view, input, button) {
        const name = input.value.trim();
        if (!name) { input.focus(); this.root.status('Введите название нового подпроцесса.'); return; }
        button.disabled = view.creating = true;
        try {
            const data = await this.request(null, 'POST', {name, iteration:!!view.node._process_options.for_each});
            operation(this.root).options.flow_id.choices[data.id] = data.name + ' (неактивен)';
            this.drafts.set(data.id, {id:data.id, views:new Set(), name:data.name, revision:data.editor_revision,
                hasDraft:true, graph:JSON.stringify(data.nodes)});
            this.root.updateNode(view.node.id, {_process_options:{...view.node._process_options, flow_id:data.id}});
            this.root.selectNode(view.node.id);
            this.root.status('Черновик подпроцесса создан. Сохраните основную схему, чтобы закрепить связь.');
        } catch (error) {
            view.error.hidden = false;
            view.error.querySelector('button').hidden = true;
            view.error.querySelector('span').textContent = error.message;
        } finally {
            button.disabled = view.creating = false;
        }
    }

    async load(draft) {
        if (draft.loading || draft.saving) { return; }
        draft.loading = true;
        draft.error = '';
        for (const view of draft.views) {
            if (view.editor && this.root.activeEditor === view.editor) { this.root.selectNode(view.node.id); }
        }
        this.refresh(draft);
        try {
            const data = await this.request(draft.id);
            Object.assign(draft, {name:data.name, revision:data.editor_revision, hasDraft:data.has_draft,
                graph:JSON.stringify(data.nodes), baseline:null, dirty:false});
            for (const view of draft.views) { this.mount(view); }
        } catch (error) {
            draft.error = error.message;
        } finally {
            draft.loading = false;
            this.refresh(draft);
        }
    }

    mount(view) {
        const {board, tools, draft} = view;
        board.hidden = tools.hidden = false;
        const canvas = board.querySelector('.wf-diagram-canvas');
        if (!view.editor) {
            view.editor = new FlowEditor(canvas, canvas.querySelector('svg'), {
                parent:this.root, controls:tools, onSelectionChange:this.root.onSelectionChange,
                onChange:() => this.change(view),
            });
            view.editor.backToParent = () => this.root.selectNode(view.node.id);
            board.addEventListener('focus', () => view.editor.activate());
        }
        const editor = view.editor;
        editor.childName = draft.name;
        editor.childId = draft.id;
        // Connection metadata is shared, but a subprocess cannot call itself.
        const linked = structuredClone(operation(this.root));
        delete linked.options.flow_id.choices[draft.id];
        editor.setSubsystems(this.root.subsystems.map(item => item.id === linked.id ? linked : item));
        if (this.root.activeEditor === editor) { editor.selectNode(null); }
        this.render(view);
        draft.baseline ??= JSON.stringify(editor.exportData());
        draft.graph = JSON.stringify(editor.exportData());
        if (!view.section.hidden) { editor.navigation.fit(); }
    }

    render(view) {
        view.rendering = true;
        try { view.editor.importData(JSON.parse(view.draft.graph)); }
        finally { view.rendering = false; }
    }

    change(view) {
        if (view.rendering) { return; }
        const draft = view.draft;
        const graph = JSON.stringify(view.editor.exportData());
        if (draft.graph === graph) { return; }
        draft.graph = graph;
        draft.dirty = graph !== draft.baseline;
        for (const other of draft.views) {
            if (other !== view && other.editor) { this.render(other); }
        }
        this.refresh(draft);
    }

    refresh(draft) {
        const loading = draft.loading || (!draft.graph && !draft.error);
        for (const view of draft.views) {
            view.section.setAttribute('aria-busy', String(loading));
            view.fold.classList.toggle('has-changes', !!draft.dirty);
            if (draft.name) { view.name.textContent = draft.name; }
            view.state.textContent = loading ? 'Загрузка…' : draft.saving ? 'Сохранение…'
                : draft.dirty ? 'Есть правки' : draft.hasDraft ? 'Черновик' : draft.error ? '' : 'Опубликовано';
            view.state.classList.toggle('text-amber-800', !!draft.dirty);
            view.save.disabled = !draft.dirty || draft.saving || draft.loading;
            view.save.title = 'Сохранить черновик подпроцесса';
            view.error.hidden = !draft.error;
            view.error.querySelector('span').textContent = draft.error || '';
            view.error.querySelector('button').hidden = !!draft.saving;
            view.board.inert = !!draft.loading;
        }
    }

    async save(draft) {
        if (draft.saving || draft.loading || !draft.dirty) { return false; }
        const graph = draft.graph;
        draft.saving = true;
        draft.error = '';
        this.refresh(draft);
        try {
            const data = await this.request(draft.id, 'PUT', {flow_data:graph, editor_revision:draft.revision});
            draft.revision = data.editor_revision;
            draft.baseline = graph;
            draft.dirty = draft.graph !== graph;
            draft.hasDraft = true;
            this.root.status('Черновик «' + draft.name + '» сохранён. В запусках используется опубликованная версия.');
            return !draft.dirty;
        } catch (error) {
            draft.error = error.message;
            return false;
        } finally {
            draft.saving = false;
            this.refresh(draft);
        }
    }
}
