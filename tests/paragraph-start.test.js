import test from 'node:test';
import assert from 'node:assert/strict';
import {hoverTarget} from '../resources/js/paragraph-start.js';

function harness() {
    const jobs = new Map(), events = [];
    let now = 0, id = 0;
    const clock = {
        setTimeout(fn, ms) { jobs.set(++id, {fn, at:now + ms}); return id; },
        clearTimeout(key) { jobs.delete(key); },
    };
    function tick(ms) {
        now += ms;
        for (const [key, job] of [...jobs].sort((a,b) => a[1].at - b[1].at)) {
            if (jobs.has(key) && job.at <= now) { jobs.delete(key); job.fn(); }
        }
    }
    const hover = hoverTarget(p => events.push(p), () => events.push('hidden'), clock);
    return {hover, tick, events};
}

test('brief visits do not show the button or move it from the previous paragraph', () => {
    const {hover,tick,events} = harness();
    hover.enter('A'); tick(1999); hover.leave(); tick(2000);
    assert.deepEqual(events,[]);
    hover.enter('B'); tick(2000); hover.leave();
    hover.enter('C'); tick(1000); hover.leave();
    hover.enter('D'); tick(1999);
    assert.deepEqual(events,['B']);
    tick(1); tick(5000);
    assert.deepEqual(events,['B','D']);
});

test('the button stays for five seconds and does not expire under the pointer', () => {
    const {hover,tick,events} = harness();
    hover.enter('A'); tick(2000); hover.leave();
    hover.enter('B'); tick(500); hover.hold(); tick(6000);
    hover.leave(); tick(4999);
    assert.deepEqual(events,['A']);
    tick(1);
    assert.deepEqual(events,['A','hidden']);
});

test('leaving the editor cancels a pending reveal', () => {
    const {hover,tick,events} = harness();
    hover.enter('A'); tick(1000); hover.reset(); tick(5000);
    assert.deepEqual(events,['hidden']);
});
