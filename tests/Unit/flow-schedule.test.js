import test from 'node:test';
import assert from 'node:assert/strict';
import {readSchedule, scheduleCron, scheduleLabel, workflowSchedule} from '../../resources/js/flow-editor/schedule.js';

test('the simple editor reopens each schedule it generates', () => {
    const examples = {
        '* * * * *': 'Каждую минуту',
        '*/15 * * * *': 'Каждые 15 минут',
        '5 * * * *': 'Каждый час с 00:05',
        '30 */4 * * *': 'Каждые 4 часа с 00:30',
        '0 0 * * *': 'Каждый день в 00:00',
        '0 9 * * 1-5': 'По будням в 09:00',
        '15 10 * * 6,7': 'По выходным в 10:15',
        '35 14 * * 1,3,5': 'Пн, Ср, Пт в 14:35',
        '30 18 15 * *': '15-го числа каждого месяца в 18:30',
        '0 22 L * *': 'В последний день месяца в 22:00',
    };
    for (const [cron, expected] of Object.entries(examples)) {
        assert.equal(scheduleCron(readSchedule(cron)), cron);
        assert.equal(scheduleLabel(cron), expected);
    }
    assert.equal(scheduleLabel('0 9 * * MON-FRI'), 'По будням в 09:00');
    assert.equal(scheduleLabel('0 9 * * 0,6'), 'По выходным в 09:00');
});

test('changing the weekly selection cannot accidentally schedule every day', () => {
    const editor = workflowSchedule();
    editor.changeMode('weekly');
    for (let day = 1; day <= 5; day++) { editor.toggleDay(day); }
    assert.equal(editor.cron, '');
    editor.toggleDay(7);
    editor.toggleDay(2);
    editor.draft.time = '07:04';
    assert.equal(editor.cron, '4 7 * * 2,7');
    editor.draft.time = '';
    assert.equal(editor.cron, '');
});

test('manual rules keep all fields, including steps that reset at the end of an hour', () => {
    const editor = workflowSchedule();
    for (const cron of ['*/7 * * * *', '0 8,12,18 * * 1-5', '30 9 1 JAN *', '0 */5 * * *', '0 8 1 * 2']) {
        editor.draft = readSchedule(cron);
        assert.equal(editor.draft.mode, 'custom');
        editor.changeMode('daily');
        editor.changeMode('custom');
        assert.equal(editor.cron, cron);
    }
    editor.draft = readSchedule('0 9 * * *');
    editor.draft.time = '22:50';
    editor.changeMode('custom');
    assert.equal(editor.cron, '50 22 * * *');
});
