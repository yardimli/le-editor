import { sliceStyles } from './source-styles.js';
import { readingPosition } from './reading-position.js';
import { paragraphStart } from './paragraph-start.js';
import { appendFormatted, sliceRanges } from './italics';

// Match the original quote only. A second quote is often the suggested rewrite.
// Keep the DOM intact so Word revisions and paragraph offsets remain usable.
function questionPassage(card, question) {
    const quote = question.match(/[“"«]([^”"»\n]+)[”"»]/u)?.[1]?.trim();
    if (!quote) return null;
    let match = null;
    for (const paragraph of card.querySelectorAll('p[data-source]')) {
        const walker = document.createTreeWalker(paragraph, NodeFilter.SHOW_TEXT);
        const parts = [];
        let text = '';
        while (walker.nextNode()) {
            const node = walker.currentNode;
            if (node.parentElement.closest('del, .word-paragraph')) continue;
            parts.push({node, start: text.length});
            text += node.data;
        }
        const start = text.indexOf(quote);
        if (start === -1) continue;
        if (match || text.indexOf(quote, start + 1) !== -1) return null;
        const ranges = [];
        for (const {node, start: offset} of parts) {
            const from = Math.max(0, start - offset);
            const to = Math.min(node.data.length, start + quote.length - offset);
            if (from >= to) continue;
            const range = document.createRange();
            range.setStart(node, from);
            range.setEnd(node, to);
            ranges.push(range);
        }
        match = {paragraph, ranges};
    }
    return match;
}

export function startBookEditor({ $, $$, request, t }) {
    const book = window.leBook, base = `/books/${book.id}`;
    const importDialog = $('#import-progress');
    function finishImport() {
        if (importDialog?.open) importDialog.close();
    }
    const position = book.starts?.length ? readingPosition(book, $, t) : null;
    let state = {}, tokens = {}, polling = null, sending = false, chatSignature = '';
    const cards = new Map();
    const scrollBehavior = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth';
    let questionCard, questionId, passage;
    function currentQuestion() {
        if (state.editorial_stage !== 'awaiting_followup') return null;
        return state.chat?.findLast(item => item.role === 'assistant' && item.kind === 'followup');
    }
    const reminder = $('#reply-reminder');
    let remindedId;
    function updateReminder() {
        const question = currentQuestion();
        if (!question || state.chat.some(item => item.status === 'pending')) {
            if (reminder.open) reminder.close();
            return;
        }
        if (remindedId === question.id || $('#reading-dialog')?.open) return;
        $('#reply-question').textContent = question.content;
        $('#reply-question').scrollTop = 0;
        reminder.returnValue = '';
        if (!reminder.open) reminder.showModal();
        remindedId = question.id;
    }
    $('#reading-dialog').addEventListener('close', updateReminder);
    reminder.addEventListener('close', () => {
        if (!currentQuestion()) return;
        if (reminder.returnValue === 'review') jumpToQuestion();
        if (reminder.returnValue === 'reply') {
            const log = $('#chat-messages');
            log.scrollTop = log.scrollHeight;
            $('#chat-input').focus();
        }
    });
    function jumpToQuestion() {
        if (!questionCard || $('#reading-dialog')?.open) return;
        const behavior = scrollBehavior();
        if (!passage) return questionCard.scrollIntoView({block: 'start', behavior});
        const top = $('.site-header').getBoundingClientRect().bottom;
        const offset = top + (window.innerHeight - top) * .4;
        window.scrollBy({top: passage.ranges[0].getBoundingClientRect().top - offset, behavior});
    }
    function focusQuestion() {
        const question = currentQuestion();
        // Follow-up numbers are assigned by the server within the current run.
        const number = Number(question?.content.match(/^#(\d+)\s+—/u)?.[1]);
        const chunk = question && state.chunks?.find(item => item.position + 1 === number);
        const card = chunk && cards.get(chunk.id);
        if (questionId === question?.id && card === questionCard) return;
        questionCard?.classList.remove('block-question');
        passage?.paragraph.classList.remove('question-passage');
        window.CSS?.highlights?.delete('editor-question');
        questionCard = card;
        questionId = question?.id;
        passage = null;
        if (!card) return;
        card.classList.add('block-question');
        passage = questionPassage(card, question.content);
        if (passage && window.CSS?.highlights && window.Highlight) {
            window.CSS.highlights.set('editor-question', new window.Highlight(...passage.ranges));
        } else if (passage) passage.paragraph.classList.add('question-passage');
        jumpToQuestion();
    }
    let activeCard = null;
    function followEditing(queue) {
        const task = queue?.task;
        let next = null;
        if (!queue?.paused && task?.kind === 'editing' && task.run_id === state.run?.id) {
            // Explicit reviews can target completed blocks. Ordinary passes take
            // the first eligible pending block, just as EditChunk does.
            const id = task.chunk_id ?? state.chunks?.find(chunk =>
                chunk.status === 'pending' && !chunk.review_requested && !chunk.review_error
            )?.id;
            next = cards.get(id) ?? null;
        }
        if (next === activeCard) return;
        activeCard?.classList.remove('block-processing');
        activeCard = next;
        if (!activeCard) return;
        activeCard.classList.add('block-processing');
        if (!$('#reading-dialog')?.open) {
            activeCard.scrollIntoView({block: 'start', behavior: scrollBehavior()});
        }
    }
    const status = copy => { $('#chat-status').textContent = copy; };
    let savingStart = false;
    const updateStart = position && paragraphStart($('#book-blocks'), $('#paragraph-start'), async paragraph => {
        savingStart = true;
        updateSend();
        try {
            const {paragraph: number} = await request(`${base}/start-paragraph`, 'PATCH', {
                paragraph: position.numberAt(Number(paragraph.dataset.source)),
            });
            position.select(number);
            status(t('start_saved'));
        } catch (error) { status(error.message); }
        finally { savingStart = false; updateSend(); }
    });
    // Word revisions are a read-only layer over the original manuscript. Only
    // the source side of an editor replacement can carry those annotations.
    function wordNode(mark) {
        const node = document.createElement({insert:'ins', delete:'del', format:'span'}[mark.type]);
        node.className = 'word-revision word-' + mark.type;
        node.title = [t('word_' + mark.type), mark.author].filter(Boolean).join(' · ');
        if (mark.text) node.textContent = mark.text;
        if (mark.text === '¶') node.classList.add('word-paragraph');
        return node;
    }
    function appendSource(parent, text, ranges, styles, start, marks, shown) {
        const chars = Array.from(text), end = start + chars.length;
        const local = marks.filter(m => m.start === m.end
            ? !shown.has(m) && m.start >= start && m.start <= end
            : m.start < end && m.end > start);
        if (!local.length) return appendFormatted(parent, text, ranges, styles);
        const bounds = [...new Set([start, end, ...local.flatMap(m => [Math.max(start, m.start), Math.min(end, m.end)])])].sort((a,b) => a-b);
        for (const [index, a] of bounds.entries()) {
            for (const mark of local) {
                if (mark.start !== a || mark.end !== a) continue;
                parent.append(wordNode(mark));
                shown.add(mark);
            }
            const b = bounds[index + 1];
            if (b === undefined) break;
            let target = parent;
            for (const mark of local) {
                if (mark.start > a || mark.end < b) continue;
                const wrapper = wordNode(mark);
                target.append(wrapper);
                target = wrapper;
            }
            appendFormatted(target, chars.slice(a-start, b-start).join(''),
                sliceRanges(ranges || [], a-start, b-a), sliceStyles(styles || [], a-start, b-a));
        }
    }
    function renderBlocks(chunks) {
        const ids = new Set(chunks.map(chunk => chunk.id));
        for (const [id, card] of cards) if (!ids.has(id)) { card.remove(); cards.delete(id); }
        let source = 0;
        for (const chunk of chunks) {
            let offsetInBook = source;
            for (const s of chunk.segments || []) source += Array.from(s.before).length;
            let card = cards.get(chunk.id);
            if (!card) {
                card = document.createElement('article'); card.className = 'manuscript-sheet chunk-sheet';
                card.id = `block-${chunk.id}`;
                cards.set(chunk.id, card); $('#book-blocks').append(card);
            }
            const signature = `${chunk.revision}-${chunk.status}`;
            if (card.dataset.signature === signature) continue;
            card.dataset.signature = signature; card.replaceChildren();
            const toolbar = document.createElement('div'); toolbar.className = 'manuscript-toolbar block-toolbar';
            const count = document.createElement('strong');
            const edits = (chunk.segments || []).filter(segment => segment.type !== 'equal' && segment.status !== 'rejected').length;
            const last = chunk === chunks.at(-1);
            const marks = (book.wordMarks || []).filter(m => m.start === m.end
                ? m.start >= offsetInBook && (m.start < source || (last && m.start === source))
                : m.start < source && m.end > offsetInBook);
            const shown = new Set();
            count.textContent = `#${chunk.position + 1} · ${t('block_edits')}: ${edits}`;
            if (marks.length) count.textContent += ` · ${t('word_changes')}: ${new Set(marks.map(m => m.id)).size}`;
            const activity = document.createElement('span'); activity.className = 'block-activity';
            const spinner = document.createElement('span'); spinner.className = 'queue-spinner';
            const label = document.createElement('span'); label.textContent = t('running');
            activity.append(spinner, label);
            toolbar.append(count, activity); card.append(toolbar);
            const view = document.createElement('div'); view.className = 'manuscript-text review-paragraphs'; view.dataset.review = ''; card.append(view);
            let paragraph;
            const nextParagraph = (local = 0) => {
                paragraph = document.createElement('p');
                paragraph.dataset.source = offsetInBook + local;
                view.append(paragraph);
            };
            nextParagraph();
            for (const segment of chunk.segments || []) {
                if (segment.type === 'equal' || segment.status === 'rejected') {
                    const text = segment.status === 'rejected' ? segment.before : segment.after;
                    const styles = segment.status === 'rejected' ? segment.before_styles : segment.styles;
                    const italics = segment.status === 'rejected' ? segment.before_italics : segment.italics;
                    let offset = 0;
                    text.split('\n\n').forEach((part, index) => {
                        if (index) { offset += 2; nextParagraph(offset); }
                        const length = Array.from(part).length;
                        appendSource(paragraph, part, sliceRanges(italics || [], offset, length), sliceStyles(styles || [], offset, length),
                            offsetInBook + offset, marks, shown);
                        offset += length;
                    });
                } else {
                    const change = document.createElement('span'); change.className = 'change'; change.dataset.status = 'pending';
                    if (segment.before) {
                        const del = document.createElement('del');
                        appendSource(del, segment.before, segment.before_italics, segment.before_styles, offsetInBook, marks, shown);
                        change.append(del);
                    }
                    if (segment.after) { const ins = document.createElement('ins'); appendFormatted(ins, segment.after, segment.italics, segment.styles); change.append(ins); }
                    paragraph.append(change);
                }
                offsetInBook += Array.from(segment.before).length;
            }
            if (!chunk.segments?.length) for (const mark of marks) paragraph.append(wordNode(mark));
        }
    }
    function renderProgress() {
        const run = state.run, total = run?.total_chunks || state.chunk_count || 1;
        const completed = run?.completed_chunks || 0;
        $('#work-progress').value = Math.round(completed / total * 100);
        const label = run?.status === 'failed' ? 'failed' : state.can_resume ? 'editing_paused' : state.editorial_stage === 'awaiting_followup' ? 'chat_waiting_answer' : run?.status || 'no_run';
        $('#work-label').textContent = `${t(label)} · ${completed} / ${total}`;
        $('#resume-work').classList.toggle('hidden', !state.can_resume);
        $('#work-error').title = $('#work-error').textContent = run?.error ? t(run.error) : '';
        $('#pause-work').classList.toggle('hidden', !['queued', 'running'].includes(run?.status) && !state.chat?.some(item => item.status === 'pending'));
    }
    function updateSend() {
        const awaiting = state.chat?.some(item => item.status === 'pending');
        updateStart?.(!sending && !savingStart && !awaiting && !['queued','running'].includes(state.run?.status));
        $('#chat-input').placeholder = t(state.editorial_stage === 'confirming_plan' ? 'chat_confirm_placeholder'
            : state.editorial_stage === 'clarifying' ? 'chat_answer' : 'chat_placeholder');
        $('#chat-send').disabled = savingStart || sending || awaiting || (!$('#chat-input').value.trim() && state.editorial_stage !== 'awaiting_consent');
    }
    function renderChat(messages) {
        const question = currentQuestion();
        const key = JSON.stringify([question?.id, messages]);
        if (key === chatSignature) { updateSend(); return; }
        chatSignature = key;
        const log = $('#chat-messages'), atBottom = log.scrollHeight - log.scrollTop - log.clientHeight < 80;
        const scrollTop = log.scrollTop;
        log.replaceChildren();
        for (const item of messages) {
            const entry = document.createElement('article'); entry.className = `chat-message chat-${item.role}`;
            const role = document.createElement('strong'); role.textContent = t(item.role === 'user' ? 'you' : 'editorial_assistant');
            const body = document.createElement('p'); body.textContent = item.content || t('chat_agree');
            entry.append(role, body);
            if (item === question) {
                const jump = document.createElement('button');
                jump.type = 'button'; jump.className = 'button-secondary';
                jump.textContent = t('show_question_block');
                jump.addEventListener('click', jumpToQuestion);
                entry.append(jump);
            }
            if (item.status !== 'complete') {
                const hint = document.createElement('p');
                hint.className = item.status === 'pending' ? 'hint chat-pending' : 'hint';
                const reason = item.kind?.startsWith('error:') ? item.kind.slice(6) : 'chat_failed';
                hint.textContent = t(item.status === 'failed' ? reason : 'chat_pending');
                entry.append(hint);
            }
            log.append(entry);
        }
        log.scrollTop = atBottom ? log.scrollHeight : scrollTop; updateSend();
    }
    async function refresh(force = false) {
        if (polling) { if (!force) return polling; await polling; }
        const query = new URLSearchParams({all: 1, ...Object.fromEntries(Object.entries(tokens).map(([key, value]) => [`known_${key}`, value]))});
        polling = request(`${base}/state?${query}`).then(update => {
            tokens = update.tokens; state = {...state, ...update};
            window.leQueueState = update.queue;
            $('#book-title').textContent = state.title;
            renderChat(state.chat || []); renderProgress();
            if (update.chunks) {
                renderBlocks(update.chunks);
                // Close before the reading-position dialog can take focus.
                finishImport();
                position?.render(state.run, update.chunks);
            }
            if (position && 'pending_start' in update && !savingStart) position.marker(update.pending_start);
            followEditing(update.queue);
            focusQuestion();
            updateReminder();
            return update.queue;
        }).finally(() => {
            // Keep the queue's connection error and retry control accessible.
            finishImport();
            polling = null;
        });
        return polling;
    }
    $('#chat-input').addEventListener('input', updateSend);
    $('#chat-input').addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && event.keyCode !== 229) {
            event.preventDefault(); if (!$('#chat-send').disabled) $('#chat-form').requestSubmit();
        }
    });
    $('#chat-form').addEventListener('submit', async event => {
        event.preventDefault(); if (sending || $('#chat-send').disabled) return;
        sending = true; updateSend();
        const content = $('#chat-input').value;
        try {
            const scope = position?.scope() || {};
            await request(`${base}/chat`, 'POST', {content, ...scope});
            window.dispatchEvent(new Event('queue-interrupt'));
            followEditing(null);
            if ($('#chat-input').value === content) $('#chat-input').value = '';
            status(''); await refresh(true);
            window.dispatchEvent(new Event('queue-poll'));
        } catch (error) { status(error.message); }
        finally { sending = false; chatSignature = ''; renderChat(state.chat || []); }
    });
    $('#resume-work').addEventListener('click', async event => {
        if (!state.can_resume || sending || savingStart) return;
        const button = event.currentTarget;
        button.disabled = true;
        try {
            await request(`${base}/resume`, 'POST', {run_id: state.run.id});
            await refresh(true);
            window.dispatchEvent(new Event('queue-poll'));
        } catch (error) { status(error.message); }
        finally { button.disabled = false; }
    });
    $('#pause-work').addEventListener('click', async event => {
        event.target.disabled = true;
        try {
            await request(`${base}/cancel`, 'POST', {});
            window.dispatchEvent(new Event('queue-interrupt'));
            await refresh(true);
        }
        catch (error) { status(error.message); }
        finally { event.target.disabled = false; }
    });
    if (typeof ResizeObserver !== 'undefined') {
        const header = $('.site-header');
        new ResizeObserver(() => document.documentElement.style.setProperty('--editor-header-height', `${header.getBoundingClientRect().height}px`)).observe(header);
    }
    window.addEventListener('queue-updated', () => {
        renderProgress();
        followEditing(window.leQueueState);
    });
    updateSend();
    return {poll: () => refresh()};
}
