// Use the original paragraph as the bookmark. Block IDs change on every new run.
function atOrBefore(items, test) {
    let low = 0, high = items.length;
    while (low < high) {
        const mid = Math.floor((low + high) / 2);
        if (test(items[mid])) low = mid + 1;
        else high = mid;
    }
    return Math.max(0, low - 1);
}

export function readingPosition(book, $, t) {
    const dialog = $('#reading-dialog');
    const key = `le:reading:${book.user}:${book.id}`;
    const starts = book.starts;
    let paragraphs = [], initialized = false, tracking = false, timer, first;
    const header = () => $('.site-header').getBoundingClientRect().bottom + 20;
    const numberAt = offset => atOrBefore(starts, start => start <= offset) + 1;
    const nodeAt = number => paragraphs[atOrBefore(paragraphs, p => Number(p.dataset.source) <= starts[number - 1])];
    let marked, selected = book.pendingStart ? book.chosenStart : null;
    function marker(number) {
        selected = number;
        if (marked) delete marked.dataset.startLabel;
        marked = number && paragraphs.length ? nodeAt(number) : null;
        if (marked) marked.dataset.startLabel = t('start_marker');
    }
    function store(number) {
        try { window.localStorage.setItem(key, String(number)); } catch { /* Storage may be disabled. */ }
    }
    function save() {
        if (!tracking || !paragraphs.length) return;
        const line = header();
        const index = atOrBefore(paragraphs, p => p.getBoundingClientRect().top <= line);
        store(numberAt(Number(paragraphs[index].dataset.source)));
    }
    function jump(number) {
        const node = nodeAt(number);
        window.scrollTo({top: number === 1 ? 0 : window.scrollY + node.getBoundingClientRect().top - header(), behavior: 'instant'});
    }
    function open(run, chunks) {
        if (!paragraphs.length) return;
        let saved;
        try { saved = Number(window.localStorage.getItem(key)); } catch { /* Use server progress. */ }
        const inProgress = run?.completed_chunks > 0 || ['running', 'queued'].includes(run?.status);
        const pending = inProgress && chunks.find(chunk => chunk.status === 'pending');
        const resume = pending && document.getElementById(`block-${pending.id}`)?.querySelector('p[data-source]');
        const fallback = resume ? numberAt(Number(resume.dataset.source)) : book.chosenStart;
        const returning = Number.isInteger(saved) && saved > 0 && saved <= starts.length;
        const number = selected || (returning ? saved : fallback || (book.lastTracked ? book.lastTracked + 1 : 1));
        if (!(number > 1 && number <= starts.length)) {
            if (!inProgress && (book.lastTracked || book.chosenStart)) first = 1;
            tracking = true;
            return;
        }
        tracking = false;
        const node = nodeAt(number);
        jump(number);
        node.classList.add('reading-target');
        $('#reading-title').textContent = t(returning || fallback ? 'read_return' : 'read_word');
        $('#reading-detail').textContent = t(inProgress ? 'read_position' : 'read_scope').replace(':number', number);
        const copy = node.cloneNode(true);
        copy.querySelectorAll('del, .word-paragraph').forEach(mark => mark.remove());
        const preview = copy.textContent.trim();
        $('#reading-preview').textContent = preview.length > 160 ? preview.slice(0, 160) + '…' : preview;
        dialog.returnValue = '';
        dialog.addEventListener('close', () => {
            node.classList.remove('reading-target');
            const choice = dialog.returnValue === 'beginning' ? 1 : number;
            if (!inProgress) {
                first = choice;
                if (selected) marker(choice);
            }
            jump(choice);
            store(choice);
            tracking = true;
        }, {once:true});
        dialog.showModal();
    }
    window.addEventListener('scroll', () => {
        if (!tracking) return;
        clearTimeout(timer);
        timer = setTimeout(save, 180);
    }, {passive:true});
    window.addEventListener('pagehide', save);
    document.addEventListener('visibilitychange', () => { if (document.hidden) save(); });
    window.addEventListener('pageshow', event => {
        if (event.persisted && !dialog.open) { initialized = false; tracking = false; refresh(); }
    });
    let latest;
    function refresh() {
        if (!latest || initialized || !paragraphs.length) return;
        initialized = true;
        open(latest.run, latest.chunks);
    }
    return {
        render(run, chunks) {
            paragraphs = [...document.querySelectorAll('#book-blocks p[data-source]')].filter(p => p.textContent.trim());
            latest = {run, chunks};
            marker(selected);
            refresh();
        },
        numberAt,
        marker,
        select(number) {
            first = undefined; // The explicit selection has already been saved server-side.
            marker(number);
            store(number);
        },
        scope() { return first ? {start_paragraph:first} : {}; },
    };
}
