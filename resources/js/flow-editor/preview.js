import {objectPaths} from './mapping.js';

async function* previewEvents(body) {
    const reader = body.pipeThrough(new TextDecoderStream()).getReader();
    let pending = '';
    try {
        while (true) {
            const {value, done} = await reader.read();
            if (done) { break; }
            const lines = (pending + value).split('\n');
            pending = lines.pop();
            for (const line of lines) {
                if (line.trim()) { yield JSON.parse(line); }
            }
        }
        if (pending.trim()) { yield JSON.parse(pending); }
    } finally {
        reader.releaseLock();
    }
}

export const previewPanel = {
    testRun: null,
    pacePreview: true,

    stepName(id) {
        const node = window.flowEditor.nodes.get(id);
        return node ? window.flowEditor.nodeTitle(node) : id;
    },
    closePreview() {
        this.testRun = null;
        window.flowEditor.canvas.removeAttribute('data-testing');
        window.flowEditor.canvas.querySelectorAll('.wf-diagram').forEach(el => el.inert = false);
        window.flowEditor.highlight([]);
    },
    async watchPreview(response, input) {
        const editor = window.flowEditor;
        editor.cancelConnecting();
        editor.selectNode(null);
        editor.canvas.setAttribute('data-testing', '');
        editor.canvas.querySelectorAll('.wf-diagram').forEach(el => el.inert = true);
        this.mobilePanel = '';
        this.lastPaths = {original: objectPaths(input)};
        this.testRun = {status: 'running', steps: []};
        this.$refs.runDialog.close();
        await this.$nextTick();
        this.$refs.testHeading.focus({preventScroll: true});

        let lastChange = 0;
        try {
            for await (const event of previewEvents(response.body)) {
                if (event.type === 'complete') {
                    this.testRun.status = event.status;
                    return;
                }
                // Give rapid transitions a chance to paint when several events arrive together.
                const delay = lastChange + 350 - performance.now();
                if (this.pacePreview && !document.hidden && delay > 0) {
                    await new Promise(resolve => setTimeout(resolve, delay));
                }
                lastChange = performance.now();
                const step = event.step;
                if (event.type === 'started') {
                    this.testRun.steps.push({...step, status: 'running'});
                    editor.element(step.id).dataset.run = 'running';
                    editor.focusNode(step.id);
                } else if (event.type === 'finished') {
                    const status = step.error ? 'failed' : 'success';
                    const current = this.testRun.steps.find(item => item.id === step.id);
                    if (current) { Object.assign(current, step, {status}); }
                    else {
                        this.testRun.steps.push({...step, status});
                        editor.focusNode(step.id);
                    }
                    editor.element(step.id).dataset.run = status;
                    if (!step.error || step.handled) { this.lastPaths[step.id] = objectPaths(step.output); }
                }
            }
        } catch {
            // Keep completed steps available when the stream is interrupted.
        }
        this.testRun.status = 'interrupted';
        const active = this.testRun.steps.find(step => step.status === 'running');
        if (active) {
            active.status = 'interrupted';
            editor.element(active.id).dataset.run = 'interrupted';
        }
    },
};
