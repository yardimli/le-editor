import test from 'node:test';
import assert from 'node:assert/strict';
import { readingPosition } from '../resources/js/reading-position.js';

function openBook(storage, options = {}) {
    const events = {}, elements = {};
    const $ = key => elements[key] ??= {};
    $('.site-header').getBoundingClientRect = () => ({bottom:80});
    const dialog = $('#reading-dialog');
    dialog.showModal = () => { dialog.shown = (dialog.shown || 0) + 1; };
    dialog.addEventListener = (name, fn) => events[name] = fn;
    const paragraphs = [0, 20, 50, 75].map((source, i) => ({
        dataset:{source}, textContent:'Paragraph ' + (i + 1),
        cloneNode() { return {textContent:this.textContent,querySelectorAll:() => []}; },
        classList:{add(){},remove(){}},
        getBoundingClientRect:() => ({top:100 + 300 * i - window.scrollY}),
    }));
    globalThis.window = {
        scrollY:0, scrollTo({top}) { this.scrollY = top; },
        localStorage:{getItem:k => storage.get(k), setItem:(k,v) => storage.set(k,v)},
        addEventListener:(name, fn) => events[name] = fn,
    };
    globalThis.document = {querySelectorAll:() => paragraphs, addEventListener(){}};
    const position = readingPosition({user:1,id:10,starts:[0,20,50,75],lastTracked:2,...options}, $, key => key);
    const render = run => position.render(run, []);
    const choose = value => { dialog.returnValue = value; events.close(); };
    return {position,render,choose,events,dialog,$};
}

test('jump to the paragraph following tracked edits and ask only once per opening', () => {
    const h = openBook(new Map());
    h.render(); h.render();
    assert.equal(window.scrollY, 600);
    assert.equal(h.dialog.shown, 1);
    assert.equal(h.$('#reading-preview').textContent,'Paragraph 3');
    h.choose('continue');
    assert.deepEqual(h.position.scope(),{start_paragraph:3});
});

test('saved paragraph wins on return, with a choice to start at the beginning', () => {
    const storage = new Map();
    const h = openBook(storage);
    h.render(); h.choose('continue');
    window.scrollY = 900;
    h.events.pagehide();
    const next = openBook(storage);
    next.render();
    assert.equal(window.scrollY,900);
    assert.equal(next.$('#reading-title').textContent,'read_return');
    next.choose('beginning');
    assert.equal(window.scrollY,0);
    assert.deepEqual(next.position.scope(),{start_paragraph:1});
    const other = openBook(storage,{id:11,lastTracked:null});
    other.render();
    assert.equal(other.dialog.shown,undefined);
});

test('returning to the top during an existing run does not reset editing progress', () => {
    const h = openBook(new Map([['le:reading:1:10','2']]));
    h.render({completed_chunks:1});
    assert.equal(window.scrollY,300);
    h.choose('beginning');
    assert.deepEqual(h.position.scope(),{});
});
