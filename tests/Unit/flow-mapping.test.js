import test from 'node:test';
import assert from 'node:assert/strict';
import {buildMapping, mappingRows, objectPaths} from '../../resources/js/flow-editor/mapping.js';

test('reopens and saves a mapping with multiple destinations, an object merge and an empty destination list', () => {
    const existing = {
        'original.order.total': ['price', 'order.total'],
        'previous-step': '',
        'original.номер': 'customer.code',
        'unused.value': [],
    };
    assert.deepEqual(buildMapping(mappingRows(existing)), existing);
    assert.deepEqual(buildMapping([]), {});
});

test('incomplete and duplicate field pairs cannot replace the saved mapping', () => {
    const [row] = mappingRows({'original.id': 'contact.id'});
    assert.throws(() => buildMapping([{...row, target:''}]));
    assert.throws(() => buildMapping([{...row, field:'contact..id'}]));
    assert.throws(() => buildMapping([row, {...row}]));
    assert.deepEqual(buildMapping([row, {...row, target:'order.id'}]), {'original.id':['contact.id','order.id']});
});

test('source suggestions include objects and indexed list elements with empty scalar values', () => {
    const data = {order:{items:[{price:0}]}, active:false, note:null};
    assert.deepEqual(objectPaths(data), ['order','order.items','order.items.0','order.items.0.price','active','note']);
});

