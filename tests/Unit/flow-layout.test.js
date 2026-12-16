import test from 'node:test';
import assert from 'node:assert/strict';
import {connectionPaths, expandedPositions, layoutNodes} from '../../resources/js/flow-editor/layout.js';

function boxes(graph, sizes = {}) {
    return Object.entries(graph).map(([id, next]) => ({
        id, next, x:12, y:30, width:176, height:136, ...sizes[id],
    }));
}

function arranged(input) {
    const positions = layoutNodes(input);
    return input.map(box => ({...box, ...positions.get(box.id)}));
}

function center(box) {
    return box.y + box.height / 2;
}

test('an inline iteration leaves room for both exits without changing the saved coordinates', () => {
    const nodes = boxes({before:['files'], files:['ok','error'], error:['ok'], ok:['finish'], finish:[], elsewhere:[]}, {
        before:{x:0}, files:{x:320, width:560, height:324, expanded:true},
        error:{x:480,y:390}, ok:{x:640}, finish:{x:960}, elsewhere:{x:640, y:920},
    });
    const saved = structuredClone(nodes);
    const byId = Object.fromEntries(expandedPositions(nodes).map(node => [node.id,node]));
    assert.ok(byId.files.x + byId.files.width < byId.ok.x);
    assert.ok(byId.files.x + byId.files.width < byId.error.x);
    assert.ok(byId.ok.x + byId.ok.width < byId.finish.x);
    assert.equal(byId.elsewhere.x, 640);
    assert.deepEqual(nodes, saved);
    nodes[1].expanded = false;
    nodes[1].width = 176;
    assert.deepEqual(expandedPositions(nodes).map(node => node.x), nodes.map(node => node.x));
});

test('a block below the expanded diagram stays in its column and clears its bottom edge', () => {
    const nodes = boxes({iteration:[], below:[]}, {iteration:{height:324,width:560,expanded:true}, below:{y:200}});
    const [first, below] = expandedPositions(nodes);
    assert.equal(first.x, below.x);
    assert.ok(first.y + first.height < below.y);
});

test('a fork and its join are centered on measured cards, independent of the initial positions', () => {
    const input = boxes({end:[], start:['a','b'], b:['end'], a:['end']}, {
        a:{width:240, height:284}, b:{x:-500}, end:{height:180},
    });
    const original = structuredClone(input);
    const output = arranged(input);
    const [end, start, b, a] = output;
    assert.ok(start.x + start.width < a.x);
    assert.equal(a.x, b.x);
    assert.ok(a.y + a.height < b.y);
    assert.ok(a.x + a.width < end.x);
    assert.equal(center(start), (center(a) + center(b)) / 2);
    assert.equal(center(end), center(start));
    assert.deepEqual(arranged(output), output);
    assert.deepEqual(input, original);
});

test('branches sharing a destination stay together without changing the order of transitions', () => {
    const [start, a, b, c, merge, single] = arranged(boxes({
        start:['a','b','c'], a:['merge'], b:['single'], c:['merge'], merge:[], single:[],
    }));
    assert.deepEqual(start.next, ['a','b','c']);
    assert.equal(center(b), center(single));
    assert.ok((b.y < a.y && b.y < c.y) || (b.y > a.y && b.y > c.y));
    assert.equal(center(merge), (center(a) + center(c)) / 2);
});

test('separate chains and loose cards occupy disjoint areas, including tall cards', () => {
    const input = boxes({a:['b'], c:['d'], b:[], d:[], e:[], f:[], g:[], h:[]}, {
        b:{height:320}, e:{height:300},
    });
    const [a, c, b, d, e, f, g, h] = arranged(input);
    assert.equal(center(a), center(b));
    assert.equal(center(c), center(d));
    assert.ok(c.y > b.y + b.height);
    assert.ok(e.y > d.y + d.height);
    assert.equal(e.y, f.y);
    assert.ok(f.x > e.x + e.width);
    assert.ok(g.y > e.y + e.height);
    assert.equal(g.y, h.y);
});

test('transitions that skip columns use distinct lanes outside intervening cards', () => {
    const graph = arranged(boxes({start:['a','end'], a:['b','end'], b:['end'], end:[]}));
    const [, a, b, end] = graph;
    const paths = connectionPaths(graph);
    const bypasses = paths.filter(edge => edge.to === 'end' && edge.from !== 'b');
    assert.equal(bypasses.length, 2);
    assert.ok(Math.abs(bypasses[0].labelY - bypasses[1].labelY) >= 28);
    for (const {d, labelX, labelY} of bypasses) {
        assert.match(d, / H/);
        assert.ok(labelX >= a.x && labelX < end.x);
        assert.ok(labelY + 14 < b.y || labelY - 14 > b.y + b.height);
    }
    assert.deepEqual(connectionPaths(structuredClone(graph)), paths);
});

test('crossing transitions have separate clickable labels', () => {
    const graph = arranged(boxes({start:['a','b'], a:['x','y'], b:['y','x'], x:[], y:[]}));
    const labels = connectionPaths(graph).filter(edge => ['a','b'].includes(edge.from));
    assert.equal(labels.length, 4);
    for (const label of labels) {
        for (const other of labels) {
            if (label === other) { continue; }
            assert.ok(Math.hypot(label.labelX - other.labelX, label.labelY - other.labelY) >= 28);
        }
    }
});

test('empty and incomplete drafts are safe and cycles never produce partial positions', () => {
    assert.equal(layoutNodes([]).size, 0);
    const draft = boxes({start:['missing']});
    assert.equal(layoutNodes(draft).size, 1);
    assert.deepEqual(connectionPaths(draft), []);
    assert.equal(layoutNodes(boxes({start:['end'], end:[], a:['b'], b:['a']})), null);
});
