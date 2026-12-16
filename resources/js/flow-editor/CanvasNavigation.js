const zoomSteps = [0.1, 0.25, 0.5, 0.75, 1, 1.25, 1.5, 2, 2.5, 3];
const worldMargin = 1024;
const edgeScrollZone = 48; // CSS pixels
const maxEdgeScrollSpeed = 800; // CSS pixels per second

function edgeScrollSpeed(position, size) {
    const zone = Math.min(edgeScrollZone, size / 2);
    if (zone <= 0) { return 0; }
    const nearStart = Math.max(0, 1 - position / zone);
    const nearEnd = Math.max(0, 1 - (size - position) / zone);
    return (nearEnd - nearStart) * maxEdgeScrollSpeed;
}

function svgElement(tag, attributes) {
    const element = document.createElementNS('http://www.w3.org/2000/svg', tag);
    for (const [name, value] of Object.entries(attributes)) { element.setAttribute(name, value); }
    return element;
}

export class CanvasNavigation {
    scale = 1;
    bounds = null;
    draggingMap = false;

    constructor(canvas, controls) {
        this.canvas = canvas;
        this.surface = canvas.parentElement;
        this.viewport = this.surface.parentElement;
        this.map = controls.querySelector('#workflow-minimap');
        this.frame = this.map?.querySelector('[data-map-frame]');
        this.zoomIn = controls.querySelector('[data-zoom=in]');
        this.zoomOut = controls.querySelector('[data-zoom=out]');
        this.percent = controls.querySelector('[data-zoom=reset]');
        this.fitButton = controls.querySelector('[data-zoom=fit]');
        this.zoomIn.addEventListener('click', () => this.zoomAt(zoomSteps.find(s => s > this.scale) ?? zoomSteps.at(-1)));
        this.zoomOut.addEventListener('click', () => this.zoomAt(zoomSteps.findLast(s => s < this.scale) ?? zoomSteps[0]));
        this.percent.addEventListener('click', () => this.zoomAt(1));
        this.fitButton.addEventListener('click', () => this.fit());
        this.viewport.addEventListener('scroll', () => this.updateMap(), {passive:true});
        this.viewport.addEventListener('wheel', event => {
            if (!this.map) { event.stopPropagation(); }
            if (event.shiftKey || !event.deltaY || Math.abs(event.deltaX) > Math.abs(event.deltaY)) { return; }
            event.preventDefault();
            const rect = this.viewport.getBoundingClientRect();
            const unit = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? this.viewport.clientHeight : 1;
            const factor = Math.exp(-Math.max(-300, Math.min(300, event.deltaY * unit)) / 500);
            const min = Math.min(this.scale, zoomSteps[0]);
            this.zoomAt(Math.max(min, Math.min(zoomSteps.at(-1), this.scale * factor)), (event.clientX - rect.left) / this.outerScale, (event.clientY - rect.top) / this.outerScale);
        }, {passive:false});
        if (this.map) { this.bindMap(); }
        this.layout();
        this.observer = new ResizeObserver(() => this.layout());
        this.observer.observe(this.viewport);
    }

    get outerScale() { return this.viewport.getBoundingClientRect().width / this.viewport.offsetWidth || 1; }
    get screenScale() { return this.scale * this.outerScale; }
    get minX() { return Math.min(-worldMargin, this.bounds?.left ?? 0); }
    get minY() { return Math.min(-worldMargin, this.bounds?.top ?? 0); }

    layout() {
        const {canvas, surface, viewport, scale} = this;
        const x = Math.ceil(-this.minX * scale + viewport.clientWidth / 2);
        const y = Math.ceil(-this.minY * scale + viewport.clientHeight / 2);
        const left = viewport.scrollLeft + x - canvas.offsetLeft;
        const top = viewport.scrollTop + y - canvas.offsetTop;
        canvas.style.left = x + 'px';
        canvas.style.top = y + 'px';
        canvas.style.transform = 'scale(' + scale + ')';
        const right = Math.max(canvas.offsetWidth, this.bounds?.right ?? 0);
        const bottom = Math.max(canvas.offsetHeight, this.bounds?.bottom ?? 0);
        surface.style.width = Math.ceil(x + (right + worldMargin) * scale + viewport.clientWidth / 2) + 'px';
        surface.style.height = Math.ceil(y + (bottom + worldMargin) * scale + viewport.clientHeight / 2) + 'px';
        const grid = scale * 18 * (scale < 0.5 ? 4 : 1);
        surface.style.backgroundSize = grid + 'px ' + grid + 'px';
        surface.style.backgroundPosition = x + 'px ' + y + 'px';
        viewport.scrollTo(left, top);
        this.percent.textContent = Number((scale * 100).toFixed(scale < 0.01 ? 1 : 0)) + '%';
        this.zoomOut.disabled = scale <= zoomSteps[0];
        this.zoomIn.disabled = scale >= zoomSteps.at(-1);
        this.fitButton.disabled = !this.bounds;
        this.updateMap();
    }

    worldAt(x, y) {
        return {
            x:(this.viewport.scrollLeft + x - this.canvas.offsetLeft) / this.scale,
            y:(this.viewport.scrollTop + y - this.canvas.offsetTop) / this.scale,
        };
    }

    dragPoint(clientX, clientY, elapsedSeconds) {
        const {viewport} = this;
        const rect = viewport.getBoundingClientRect();
        const x = Math.max(0, Math.min(viewport.clientWidth, (clientX - rect.left) / this.outerScale - viewport.clientLeft));
        const y = Math.max(0, Math.min(viewport.clientHeight, (clientY - rect.top) / this.outerScale - viewport.clientTop));
        const vx = edgeScrollSpeed(x, viewport.clientWidth);
        const vy = edgeScrollSpeed(y, viewport.clientHeight);
        viewport.scrollBy(vx * elapsedSeconds, vy * elapsedSeconds);
        return {...this.worldAt(x, y), atEdge: vx !== 0 || vy !== 0};
    }

    centerOn(point, x = this.viewport.clientWidth / 2, y = this.viewport.clientHeight / 2) {
        this.viewport.scrollTo(this.canvas.offsetLeft + point.x * this.scale - x, this.canvas.offsetTop + point.y * this.scale - y);
        this.updateMap();
    }

    zoomAt(scale, x = this.viewport.clientWidth / 2, y = this.viewport.clientHeight / 2) {
        if (this.scale === scale) { return; }
        const point = this.worldAt(x, y);
        this.scale = scale;
        this.layout();
        this.centerOn(point, x, y);
    }

    fit(focus = null) {
        if (!this.bounds) { return; }
        const {left, top, right, bottom} = this.bounds;
        const width = this.viewport.clientWidth;
        const height = this.map ? Math.max(this.viewport.clientHeight / 2, this.viewport.clientHeight - this.map.parentElement.offsetHeight - 20) : this.viewport.clientHeight;
        const padding = this.map ? 48 : 24;
        const availableWidth = Math.max(1, width - padding), availableHeight = Math.max(1, height - padding);
        const fitScale = Math.min(1, availableWidth / (right - left), availableHeight / (bottom - top));
        // Keep large layouts readable. The explicit overview button still fits all nodes.
        this.scale = focus ? Math.max(0.55, fitScale) : fitScale;
        const center = (start, end, available, point) => {
            const radius = available / this.scale / 2;
            if (!focus || end - start <= radius * 2) { return (start + end) / 2; }
            return Math.max(start + radius, Math.min(point, end - radius));
        };
        this.layout();
        this.centerOn({
            x:center(left, right, availableWidth, focus?.x),
            y:center(top, bottom, availableHeight, focus?.y),
        }, width / 2, height / 2);
    }

    renderGraph(nodes, paths, edgeBounds) {
        const colors = {start:'#0d9488', condition:'#d97706', action:'#6366f1'};
        const boxes = [];
        let left = Infinity, top = Infinity, right = -Infinity, bottom = -Infinity;
        for (const node of nodes) {
            const x = node.offsetLeft, y = node.offsetTop, width = node.offsetWidth, height = node.offsetHeight;
            left = Math.min(left, x); top = Math.min(top, y);
            right = Math.max(right, x + width); bottom = Math.max(bottom, y + height);
            boxes.push(svgElement('rect', {x,y,width,height,rx:8,fill:colors[node.dataset.kind]}));
        }
        if (edgeBounds) {
            left = Math.min(left, edgeBounds.x); top = Math.min(top, edgeBounds.y);
            right = Math.max(right, edgeBounds.x + edgeBounds.width); bottom = Math.max(bottom, edgeBounds.y + edgeBounds.height);
        }
        this.bounds = boxes.length ? {left,top,right,bottom} : null;
        this.map?.querySelector('[data-map-nodes]').replaceChildren(...boxes);
        this.map?.querySelector('[data-map-edges]').replaceChildren(...paths.map(d => svgElement('path', {d,'vector-effect':'non-scaling-stroke'})));
        this.layout();
    }

    updateMap() {
        if (!this.map) { return; }
        const {x, y} = this.worldAt(0, 0);
        const width = this.viewport.clientWidth / this.scale, height = this.viewport.clientHeight / this.scale;
        for (const [key, value] of Object.entries({x,y,width,height})) { this.frame.setAttribute(key, value); }
        if (this.draggingMap || !width || !height) { return; }
        const left = Math.min(x, this.bounds?.left ?? x), top = Math.min(y, this.bounds?.top ?? y);
        const right = Math.max(x + width, this.bounds?.right ?? x), bottom = Math.max(y + height, this.bounds?.bottom ?? y);
        const pad = Math.max(right - left, bottom - top) * 0.04;
        this.map.setAttribute('viewBox', [left - pad, top - pad, right - left + pad * 2, bottom - top + pad * 2].join(' '));
    }

    bindMap() {
        const map = this.map;
        map.addEventListener('keydown', event => {
            const offsets = {ArrowLeft:[-1,0], ArrowRight:[1,0], ArrowUp:[0,-1], ArrowDown:[0,1]};
            const offset = offsets[event.key];
            if (!offset) { return; }
            event.preventDefault();
            this.viewport.scrollBy(offset[0] * this.viewport.clientWidth / 4, offset[1] * this.viewport.clientHeight / 4);
        });
        map.addEventListener('pointerdown', event => {
            if (event.button !== 0 || this.draggingMap) { return; }
            const {pointerId, clientX, clientY} = event;
            const inverse = map.getScreenCTM().inverse();
            const pointAt = (x, y) => new DOMPoint(x, y).matrixTransform(inverse);
            const start = pointAt(clientX, clientY);
            const center = event.target === this.frame ? this.worldAt(this.viewport.clientWidth / 2, this.viewport.clientHeight / 2) : start;
            this.draggingMap = true;
            map.setPointerCapture(pointerId);
            this.centerOn(center);
            const move = pointer => {
                if (pointer.pointerId !== pointerId) { return; }
                const point = pointAt(pointer.clientX, pointer.clientY);
                this.centerOn({x:center.x + point.x - start.x, y:center.y + point.y - start.y});
            };
            const release = pointer => {
                if (pointer.pointerId !== pointerId) { return; }
                if (Math.hypot(pointer.clientX - clientX, pointer.clientY - clientY) < 3) { this.centerOn(start); }
            };
            const finish = pointer => {
                if (pointer.pointerId !== pointerId) { return; }
                map.removeEventListener('pointermove', move);
                map.removeEventListener('pointerup', release);
                map.removeEventListener('lostpointercapture', finish);
                this.draggingMap = false;
                this.updateMap();
            };
            map.addEventListener('pointermove', move);
            map.addEventListener('pointerup', release);
            map.addEventListener('lostpointercapture', finish);
        });
    }
}
