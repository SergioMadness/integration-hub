const columnGap = 120;
const rowGap = 52;
const margin = 48;

// Move only the neighbors displaced by an expanded call, including later blocks in their lane.
export function expandedPositions(boxes) {
    const placed = new Map();
    for (const source of [...boxes].sort((a, b) => a.x - b.x || a.y - b.y)) {
        const box = {...source};
        for (const previous of placed.values()) {
            if (!previous.expanded && !previous.moved && !box.expanded) { continue; }
            if (box.x >= previous.x + previous.width + 32) { continue; }
            const successor = previous.expanded && previous.next.includes(box.id) && source.x > previous.originalX;
            if (!successor && (box.y >= previous.y + previous.height + 20 || previous.y >= box.y + box.height + 20)) { continue; }
            if (Math.abs(previous.originalX - source.x) < 64 && source.y > previous.originalY) {
                box.y = previous.y + previous.height + rowGap;
            } else {
                box.x = previous.x + previous.width + columnGap;
            }
            box.moved = true;
        }
        placed.set(box.id, {...box, originalX:source.x, originalY:source.y});
    }
    return boxes.map(box => {
        const {x, y} = placed.get(box.id);
        return {...box, x, y};
    });
}

// Pool overlapping runs so a fork stays centered even with different card heights.
function alignColumn(column, neighbors, keepBranches = false) {
    for (const node of column) {
        const adjacent = node[neighbors].filter(other => Math.abs(other.rank - node.rank) === 1);
        // Once the order is settled, don't pull parallel branches together at a join.
        if (keepBranches && adjacent.length === 1 && adjacent[0].parents.length > 1) {
            node.target = node.center;
            continue;
        }
        node.target = adjacent.length
            ? adjacent.reduce((sum, other) => sum + other.center, 0) / adjacent.length
            : node.center;
    }
    column.sort((a, b) => a.target - b.target);

    const runs = [];
    let offset = 0;
    for (const node of column) {
        node.offset = offset + node.height / 2;
        offset += node.height + rowGap;
        const run = {start:node.target - node.offset, nodes:[node]};
        while (runs.length && runs.at(-1).start > run.start) {
            const before = runs.pop();
            run.start = (before.start * before.nodes.length + run.start * run.nodes.length)
                / (before.nodes.length + run.nodes.length);
            run.nodes.unshift(...before.nodes);
        }
        runs.push(run);
    }
    for (const run of runs) {
        for (const node of run.nodes) { node.center = run.start + node.offset; }
    }
}

function layoutComponent(component, positions, top) {
    // A join belongs after its longest incoming branch.
    const ready = component.filter(node => !node.parents.length);
    const columns = [];
    for (const node of ready) {
        (columns[node.rank] ??= []).push(node);
        for (const child of node.children) {
            child.rank = Math.max(child.rank, node.rank + 1);
            if (--child.remaining === 0) { ready.push(child); }
        }
    }
    if (ready.length !== component.length) { return null; }

    // Sweep both ways so the order at splits also takes later joins into account.
    for (let pass = 0; pass < 3; pass++) {
        for (const column of columns) { alignColumn(column, 'parents'); }
        for (let i = columns.length - 2; i >= 0; i--) { alignColumn(columns[i], 'children', pass === 2); }
    }

    const shift = top - Math.min(...component.map(node => node.center - node.height / 2));
    let x = margin, bottom = top;
    for (const column of columns) {
        for (const node of column) {
            const y = Math.round(shift + node.center - node.height / 2);
            positions.set(node.id, {x, y});
            bottom = Math.max(bottom, y + node.height);
        }
        x += Math.max(...column.map(node => node.width)) + columnGap;
    }
    return bottom;
}

export function layoutNodes(boxes) {
    const nodes = new Map(boxes.map(({id, width, height}) => [id, {
        id, width, height, parents:[], children:[], rank:0, center:0, remaining:0,
    }]));
    for (const {id, next} of boxes) {
        for (const to of next) {
            const child = nodes.get(to);
            if (!child) { continue; }
            nodes.get(id).children.push(child);
            child.parents.push(nodes.get(id));
            child.remaining++;
        }
    }

    const positions = new Map(), loose = [];
    let top = margin;
    for (const node of nodes.values()) {
        if (positions.has(node.id)) { continue; }
        if (!node.parents.length && !node.children.length) {
            loose.push(node);
            continue;
        }
        const component = new Set([node]);
        for (const current of component) {
            current.parents.forEach(parent => component.add(parent));
            current.children.forEach(child => component.add(child));
        }
        const bottom = layoutComponent([...component], positions, top);
        if (bottom === null) { return null; }
        top = bottom + rowGap * 2;
    }

    if (!loose.length) { return positions; }
    const columns = Math.ceil(Math.sqrt(loose.length));
    const step = Math.max(...loose.map(node => node.width)) + rowGap;
    for (let i = 0; i < loose.length; i += columns) {
        const row = loose.slice(i, i + columns);
        row.forEach((node, index) => positions.set(node.id, {x:margin + index * step, y:top}));
        top += Math.max(...row.map(node => node.height)) + rowGap;
    }
    return positions;
}

// Pick the closest free horizontal lane across all the intervening columns.
function bypass(edge, boxes, lanes) {
    const {x, x2, y, y2} = edge;
    if (x2 - x < columnGap * 2) { return; }
    const between = boxes.filter(box => box.x >= x + 36 && box.x + box.width <= x2 - 36);
    if (!between.length) { return; }

    const left = Math.min(x + columnGap, ...between.map(box => box.x));
    const right = Math.max(x2 - columnGap, ...between.map(box => box.x + box.width));
    const blocked = between.map(box => [box.y - rowGap / 2, box.y + box.height + rowGap / 2]);
    for (const lane of lanes) {
        if (lane.left < right && lane.right > left) { blocked.push([lane.y - 36, lane.y + 36]); }
    }
    const middle = (y + y2) / 2;
    let above = middle, below = middle;
    blocked.sort((a, b) => a[0] - b[0]);
    for (const [min, max] of blocked) {
        if (below > min && below < max) { below = max; }
    }
    for (const [min, max] of blocked.reverse()) {
        if (above > min && above < max) { above = min; }
    }
    edge.lane = {left, right, y:middle - above < below - middle ? above : below};
    lanes.push(edge.lane);
}

function spreadPorts(node, edges, side, otherSide) {
    if (edges.length < 2) { return; }
    const order = edge => edge.lane?.y ?? edge[otherSide];
    edges.sort((a, b) => order(a) - order(b));
    const spacing = Math.min(28, (node.height - 32) / (edges.length - 1));
    edges.forEach((edge, index) => {
        edge[side] += (index - (edges.length - 1) / 2) * spacing;
    });
}

function curve(x, y, x2, y2) {
    const bend = Math.max(36, Math.abs(x2 - x) / 2);
    return `C${x + bend},${y} ${x2 - bend},${y2} ${x2},${y2}`;
}

// A label at the midpoint of an X would hide both the crossing and the other label.
function curveLabel(x, y, x2, y2, t) {
    const weight = t * t * (3 - 2 * t);
    const bend = Math.max(36, Math.abs(x2 - x) / 2);
    return {
        labelX:x + (x2 - x) * weight + 3 * bend * t * (1 - t) * (1 - 2 * t),
        labelY:y + (y2 - y) * weight,
    };
}

// Rebuild from visible geometry so routes also work after a reload or a manual drag.
export function connectionPaths(boxes) {
    const nodes = new Map(boxes.map(box => [box.id, {...box, incoming:[], outgoing:[]}]));
    const edges = [], lanes = [];
    for (const node of nodes.values()) {
        for (const to of node.next) {
            const target = nodes.get(to);
            if (!target) { continue; }
            const edge = {
                from:node.id, to,
                x:node.x + node.width, y:node.y + node.height / 2,
                x2:target.x, y2:target.y + target.height / 2,
            };
            bypass(edge, boxes, lanes);
            node.outgoing.push(edge);
            target.incoming.push(edge);
            edges.push(edge);
        }
    }
    for (const node of nodes.values()) {
        spreadPorts(node, node.outgoing, 'y', 'y2');
        spreadPorts(node, node.incoming, 'y2', 'y');
    }
    return edges.map(({from, to, x, y, x2, y2, lane}) => {
        const start = `M${x},${y} `;
        if (lane) {
            const d = start + curve(x, y, lane.left, lane.y) + ' H' + lane.right
                + ' ' + curve(lane.right, lane.y, x2, y2);
            return {from, to, d, labelX:lane.left + Math.min(48, (lane.right - lane.left) / 2), labelY:lane.y};
        }
        const t = nodes.get(to).incoming.length > 1 ? 0.3 : nodes.get(from).outgoing.length > 2 ? 0.7 : 0.5;
        return {from, to, d:start + curve(x, y, x2, y2), ...curveLabel(x, y, x2, y2, t)};
    });
}
