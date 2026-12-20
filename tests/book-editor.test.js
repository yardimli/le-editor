import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

class Element {
    constructor(tag = 'div') {
        this.tag = tag; this.children = []; this.nodes = new Map(); this.listeners = {}; this.dataset = {}; this.value = '';
        this.scrollTop = 0; this.scrollHeight = 0; this.clientHeight = 0;
        const classes = new Set();
        this.classList = {add: c => classes.add(c), remove: c => classes.delete(c), contains: c => classes.has(c), toggle(c, on) { if (on) classes.add(c); else classes.delete(c); }};
    }
    querySelector(key) { if (!this.nodes.has(key)) this.nodes.set(key, new Element()); return this.nodes.get(key); }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; }
    addEventListener(event, fn) { this.listeners[event] = fn; }
    remove() {}
    showModal() { this.open = true; this.opens = (this.opens || 0) + 1; }
    close(value = '') { this.open = false; this.returnValue = value; this.listeners.close?.(); }
    focus() { this.focused = true; }
    scrollIntoView(options) { this.scrolls = (this.scrolls || 0) + 1; this.scrollOptions = options; }
    requestSubmit() { this.submitted = (this.submitted || 0) + 1; }
}
function descendants(node) { return node.children.flatMap(child => [child, ...descendants(child)]); }
function harness(wordMarks = []) {
    const root = new Element(), calls = [], events = [];
    const $ = selector => root.querySelector(selector);
    const boxes = () => descendants($('#chat-messages')).filter(el => el.tag === 'input');
    const state = {tokens: {}, title: 'Book', editorial_stage: 'awaiting_consent', chat: [], chunks: [{id: 1, revision: 1, position: 0, status: 'completed', segments: [{type:'replace', before:'Old', after:'New', status:'pending'}]}]};
    const context = vm.createContext({URLSearchParams, Event, document:{createElement: tag => new Element(tag)},
        window:{leBook:{id:1,wordMarks}, addEventListener(){}, dispatchEvent(e){ events.push(e.type); }}, appendFormatted:(el,text)=>el.textContent=text, sliceRanges:()=>[], sliceStyles:()=>[]});
    const source = readFileSync(new URL('../resources/js/book-editor.js', import.meta.url), 'utf8').replace(/^import .*;\r?\n/gm, '').replace('export function startBookEditor', 'function startBookEditor');
    vm.runInContext(source, context);
    const editor = context.startBookEditor({$, $$: () => boxes(), t: key => key, request: async (url, method, data) => {
        calls.push({url,method,data});
        if (state.loadError) throw new Error('Could not load manuscript');
        if (method === 'POST' && url.endsWith('/chat')) {
            state.chat.push({id:2,role:'user',content:data.content,status:'pending'});
            return {ok:true};
        }
        return structuredClone(state);
    }});
    return {$, boxes, editor, state, calls, events, context};
}

test('a follow-up scrolls once to the current quote across formatting, then allows a manual jump', async () => {
    const h = harness();
    h.state.chunks.push({id: 85, position: 29, status: 'pending', revision: 1, segments: []});
    await h.editor.poll();
    const [other, card] = h.$('#book-blocks').children;
    const paragraph = new Element('p');
    card.querySelectorAll = () => [paragraph];
    const nodes = ['Önce. Ses ', 'silindi', 'arttı, durur', ' diye düşündüm.'].map((data, i) =>
        ({data, parentElement: {closest: () => i === 1}}));
    h.context.NodeFilter = {SHOW_TEXT: 4};
    h.context.document.createTreeWalker = () => {
        let i = 0;
        return { nextNode() { return this.currentNode = nodes[i++]; } };
    };
    h.context.document.createRange = () => ({
        setStart(node, index) { this.node = node; this.start = index; },
        setEnd(node, index) { this.text = node.data.slice(this.start, index); },
        getBoundingClientRect: () => ({top: 900}),
    });
    const highlights = new Map(), jumps = [];
    h.$('.site-header').getBoundingClientRect = () => ({bottom: 100});
    Object.assign(h.context.window, {CSS: {highlights}, Highlight: class extends Array {},
        innerHeight: 800, scrollBy: options => jumps.push(options.top)});
    h.state.editorial_stage = 'awaiting_followup';
    h.state.chat = [{id: 7, role: 'assistant', kind: 'followup', status: 'complete',
        content: '#30 — “Ses arttı, durur” ifadesini “Ses yükseldi” olarak değiştirelim mi?'}];
    delete h.state.chunks;
    await h.editor.poll();
    assert.equal(other.classList.contains('block-question'), false);
    assert.equal(card.classList.contains('block-question'), true);
    assert.equal(highlights.get('editor-question').map(r => r.text).join(''), 'Ses arttı, durur');
    await h.editor.poll();
    assert.deepEqual(jumps, [520]);
    const jump = descendants(h.$('#chat-messages')).find(n => n.tag === 'button');
    jump.listeners.click();
    assert.deepEqual(jumps, [520, 520]);
    nodes[3].data = ' Ses arttı, durur';
    h.state.chat.push({...h.state.chat[0], id: 8});
    await h.editor.poll();
    assert.equal(highlights.size, 0);
    assert.equal(card.scrolls, 1);
    h.state.editorial_stage = 'editing';
    await h.editor.poll();
    assert.equal(card.classList.contains('block-question'), false);
    assert.equal(descendants(h.$('#chat-messages')).some(n => n.tag === 'button'), false);
});

test('a question without a matching quote focuses the block without taking over the reading dialog', async () => {
    const h = harness();
    h.state.editorial_stage = 'awaiting_followup';
    h.state.chat = [{id: 1, role: 'assistant', kind: 'followup', status: 'complete', content: '#1 — Keep this paragraph?'}];
    h.$('#reading-dialog').open = true;
    await h.editor.poll();
    const card = h.$('#book-blocks').children[0];
    assert.equal(card.classList.contains('block-question'), true);
    assert.equal(card.scrolls, undefined);
    h.$('#reading-dialog').open = false;
    descendants(h.$('#chat-messages')).find(n => n.tag === 'button').listeners.click();
    assert.equal(card.scrolls, 1);
});

test('reply reminder shows once per editing question, keeps drafts and never resumes the run', async () => {
    const h = harness(), dialog = h.$('#reply-reminder'), input = h.$('#chat-input');
    input.value = 'My draft';
    h.state.editorial_stage = 'paused';
    await h.editor.poll();
    assert.equal(dialog.opens, undefined);
    h.state.editorial_stage = 'awaiting_followup';
    const question = {id: 10, role: 'assistant', kind: 'followup', status: 'complete', content: '#1 — Keep the repetition?'};
    h.state.chat = [question];
    await h.editor.poll();
    assert.equal(dialog.open, true);
    assert.equal(h.$('#reply-question').textContent, question.content);
    dialog.close('reply');
    assert.equal(input.focused, true);
    assert.equal(input.value, 'My draft');
    await h.editor.poll();
    assert.equal(dialog.opens, 1);
    assert.equal(dialog.open, false);
    h.state.chat.push({...question, id: 11, content: '#1 — Keep the punctuation?'});
    await h.editor.poll();
    assert.equal(dialog.opens, 2);
    const card = h.$('#book-blocks').children[0], previous = card.scrolls;
    dialog.close('review');
    assert.equal(card.scrolls, previous + 1);
    assert.equal(h.calls.some(call => call.method === 'POST'), false);
});

test('reminder waits for the reading dialog and closes if answered elsewhere', async () => {
    const h = harness(), dialog = h.$('#reply-reminder'), reading = h.$('#reading-dialog');
    reading.open = true;
    h.state.editorial_stage = 'awaiting_followup';
    h.state.chat = [{id: 2, role: 'assistant', kind: 'followup', status: 'complete', content: '#1 — Keep the repetition?'}];
    await h.editor.poll();
    assert.equal(dialog.opens, undefined);
    reading.close();
    assert.equal(dialog.open, true);
    h.state.editorial_stage = 'editing';
    await h.editor.poll();
    assert.equal(dialog.open, false);
});

test('sending a question during a running edit interrupts the queue and starts chat', async () => {
    const h = harness();
    h.state.editorial_stage = 'editing';
    h.state.run = {id: 7, status: 'running'};
    await h.editor.poll();
    const input = h.$('#chat-input');
    input.value = 'Why did you change this sentence?';
    input.listeners.input();
    assert.equal(h.$('#chat-send').disabled, false);
    await h.$('#chat-form').listeners.submit({preventDefault(){}});
    assert.deepEqual(h.events, ['queue-interrupt', 'queue-poll']);
    assert.equal(h.state.chat[0].status, 'pending');
    assert.equal(h.$('#chat-send').disabled, true);
});

test('editing follows the eligible block once per change and clears on pause without new chunks', async () => {
    const h = harness();
    h.state.run = {id: 7, status: 'running'};
    h.state.queue = {task: {kind: 'editing', run_id: 7}};
    h.state.chunks.push(
        {id: 2, position: 1, status: 'pending', review_error: 'failed'},
        {id: 3, position: 2, status: 'pending'},
        {id: 4, position: 3, status: 'pending'}
    );
    await h.editor.poll();
    const [done, skipped, current, next] = h.$('#book-blocks').children;
    const active = card => card.classList.contains('block-processing');
    assert.deepEqual([done, skipped, current, next].map(active), [false, false, true, false]);
    assert.ok(descendants(current.children[0]).some(n => n.className === 'queue-spinner'));
    assert.equal(current.scrollOptions.block, 'start');
    await h.editor.poll();
    assert.equal(current.scrolls, 1);
    h.state.chunks[2].status = 'completed';
    await h.editor.poll();
    assert.equal(active(current), false);
    assert.equal(next.scrolls, 1);
    delete h.state.chunks;
    h.state.queue.paused = true;
    await h.editor.poll();
    assert.equal(active(next), false);
    h.state.queue = {task: {kind: 'editing', run_id: 8}};
    await h.editor.poll();
    assert.equal(active(next), false);
    h.state.queue = {task: {kind: 'editing', run_id: 7, chunk_id: 1}};
    await h.editor.poll();
    assert.equal(active(done), true);
    h.state.queue.task = null;
    await h.editor.poll();
    assert.equal(active(done), false);
});

test('import spinner closes after the manuscript and chat render and stays closed on later polls', async () => {
    const h = harness(), dialog = h.$('#import-progress');
    h.state.chat = [{id:1,role:'assistant',content:'Welcome',status:'complete'}];
    let closes = 0;
    dialog.open = true;
    dialog.close = () => {
        assert.equal(h.$('#book-blocks').children.length,1);
        assert.equal(h.$('#chat-messages').children.length,1);
        dialog.open = false;
        closes++;
    };
    await h.editor.poll();
    await h.editor.poll();
    assert.equal(closes,1);
});

test('import dialog releases the page on load failure so retry is available', async () => {
    const h = harness(), dialog = h.$('#import-progress');
    dialog.open = true;
    dialog.close = () => { dialog.open = false; };
    h.state.loadError = true;
    await assert.rejects(h.editor.poll(), /Could not load/);
    assert.equal(dialog.open,false);
});

test('manuscript displays tracked changes without editing or decision controls', async () => {
    const h = harness(); await h.editor.poll();
    const nodes = descendants(h.$('#book-blocks'));
    assert.ok(nodes.some(n => n.tag === 'del')); assert.ok(nodes.some(n => n.tag === 'ins'));
    assert.equal(nodes.some(n => ['button','textarea','input'].includes(n.tag)), false);
});

test('imported revisions use source offsets, including across blocks and editor replacements', async () => {
    const h = harness([
        {id:'1', type:'insert', start:1, end:4, author:'Author'},
        {id:'2', type:'delete', start:2, end:2, text:'old', author:'Author'},
        {id:'3', type:'format', start:4, end:4, text:'¶', author:'Author'},
    ]);
    h.state.chunks = [
        {id:1,position:0,revision:1,segments:[{type:'equal',before:'🙂İ',after:'🙂İ'}]},
        {id:2,position:1,revision:1,segments:[{type:'replace',before:'şi',after:'new',status:'pending'}]},
    ];
    await h.editor.poll();
    await h.editor.poll();
    const nodes = descendants(h.$('#book-blocks'));
    const imported = nodes.filter(n => n.className?.includes('word-revision'));
    assert.deepEqual(imported.map(n => [n.tag,n.textContent]), [['ins','İ'],['del','old'],['ins','şi'],['span','¶']]);
    assert.ok(imported.every(n => n.title.includes('Author')));
    assert.ok(nodes.some(n => n.tag === 'ins' && n.textContent === 'new'));
    assert.ok(nodes.some(n => n.tag === 'strong' && n.textContent.includes('word_changes: 3')));
});

test('the editor swaps Pause for Resume and resumes the displayed run', async () => {
    const h = harness();
    h.state.run = {id:73, status:'running', completed_chunks:1, total_chunks:3};
    await h.editor.poll();
    assert.equal(h.$('#pause-work').classList.contains('hidden'),false);
    assert.equal(h.$('#resume-work').classList.contains('hidden'),true);
    h.state.run.status = 'cancelled';
    h.state.can_resume = true;
    await h.editor.poll();
    assert.equal(h.$('#pause-work').classList.contains('hidden'),true);
    const resume = h.$('#resume-work');
    assert.equal(resume.classList.contains('hidden'),false);
    await resume.listeners.click({currentTarget:resume});
    assert.equal(h.calls.find(c => c.url.endsWith('/resume')).data.run_id,73);
});

test('only pending chat messages show the waiting spinner', async () => {
    const h = harness();
    const waiting = () => descendants(h.$('#chat-messages')).filter(n => n.className === 'hint chat-pending');
    h.state.chat = [{role:'user',status:'pending',content:'Hello'}];
    await h.editor.poll();
    assert.equal(waiting().length, 1);
    assert.equal(waiting()[0].textContent, 'chat_pending');
    for (const status of ['complete', 'failed']) {
        h.state.chat[0].status = status;
        await h.editor.poll();
        assert.equal(waiting().length, 0);
    }
});

test('chat explains a rejected key and preserves the fallback for older failures', async () => {
    const h = harness();
    h.state.chat = [
        {role:'user',status:'failed',kind:'error:chat_user_key'},
        {role:'user',status:'failed',kind:'conversation'},
    ];
    await h.editor.poll();
    const hints = descendants(h.$('#chat-messages')).filter(n => n.className === 'hint');
    assert.deepEqual(hints.map(n => n.textContent), ['chat_user_key','chat_failed']);
});

test('Enter sends, Shift+Enter and IME composition do not submit', async () => {
    const h = harness(); await h.editor.poll();
    let prevented = 0;
    const event = {key:'Enter', shiftKey:false, isComposing:false, preventDefault(){prevented++;}};
    h.$('#chat-input').listeners.keydown(event);
    assert.equal(h.$('#chat-form').submitted, 1); assert.equal(prevented, 1);
    h.$('#chat-input').listeners.keydown({...event,shiftKey:true});
    h.$('#chat-input').listeners.keydown({...event,isComposing:true});
    assert.equal(h.$('#chat-form').submitted, 1);
});

test('planning questions and confirmation use plain chat even with legacy suggestions', async () => {
    const h = harness();
    h.state.editorial_stage = 'clarifying';
    h.state.chat = [{id:1,role:'assistant',content:'Correct grammar?',status:'complete',suggestions:[{label:'Grammar'}]}];
    await h.editor.poll();
    assert.equal(h.boxes().length, 0);
    assert.equal(h.$('#chat-input').placeholder, 'chat_answer');
    h.state.editorial_stage = 'confirming_plan';
    await h.editor.poll();
    assert.equal(h.$('#chat-input').placeholder, 'chat_confirm_placeholder');
    assert.equal(h.$('#chat-send').disabled, true);
    h.$('#chat-input').value = 'go ahead'; h.$('#chat-input').listeners.input();
    await h.$('#chat-form').listeners.submit({preventDefault(){}});
    assert.equal(h.calls.some(c => c.method === 'PATCH'), false);
    assert.equal(h.calls.find(c => c.method === 'POST').data.content, 'go ahead');
});

test('empty messages are allowed for opening consent but not ordinary conversation', async () => {
    const h = harness(); await h.editor.poll(); assert.equal(h.$('#chat-send').disabled, false);
    h.state.editorial_stage = 'ready'; await h.editor.poll(); assert.equal(h.$('#chat-send').disabled, true);
    h.$('#chat-input').value = 'Start editing'; h.$('#chat-input').listeners.input(); assert.equal(h.$('#chat-send').disabled, false);
});
