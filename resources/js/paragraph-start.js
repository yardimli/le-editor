// The old target remains clickable while the next paragraph earns its hover.
export function hoverTarget(show, hide, clock = window) {
    let current, candidate, reveal, dismiss;
    function cancelReveal() {
        clock.clearTimeout(reveal);
        candidate = null;
    }
    function cancelDismiss() {
        clock.clearTimeout(dismiss);
        dismiss = undefined;
    }
    function reset() {
        cancelReveal();
        cancelDismiss();
        current = null;
        hide();
    }
    function leave() {
        cancelReveal();
        if (!current || dismiss !== undefined) return;
        dismiss = clock.setTimeout(() => { dismiss = undefined; current = null; hide(); }, 5000);
    }
    function enter(target) {
        if (target === candidate) return;
        cancelReveal();
        if (target === current) { cancelDismiss(); return; }
        candidate = target;
        reveal = clock.setTimeout(() => {
            cancelDismiss();
            current = candidate;
            candidate = null;
            show(current);
        }, 2000);
    }
    function hold() { cancelReveal(); cancelDismiss(); }
    return {enter, leave, hold, reset};
}

export function paragraphStart(root, button, select) {
    let enabled = false, target;
    const paragraph = node => node?.closest?.('p[data-source]');
    function place() {
        if (!target?.isConnected) return;
        const rect = target.getBoundingClientRect();
        const column = button.offsetParent.getBoundingClientRect();
        button.style.left = (rect.left - column.left - button.offsetWidth - 10) + 'px';
        button.style.top = (rect.top - column.top) + 'px';
    }
    const hover = hoverTarget(p => {
        if (!enabled || !p.isConnected) return;
        target = p;
        button.hidden = false;
        place();
    }, () => { button.hidden = true; target = null; });
    root.addEventListener('pointerover', event => {
        if (!enabled || event.pointerType === 'touch') return;
        const p = paragraph(event.target);
        if (p && p !== paragraph(event.relatedTarget) && p.textContent.trim()) hover.enter(p);
    });
    root.addEventListener('pointerout', event => {
        const p = paragraph(event.target);
        if (p && p !== paragraph(event.relatedTarget)) hover.leave();
    });
    button.addEventListener('pointerenter', hover.hold);
    button.addEventListener('pointerleave', hover.leave);
    button.addEventListener('focus', hover.hold);
    button.addEventListener('blur', hover.leave);
    button.addEventListener('click', () => {
        const p = target;
        hover.reset();
        if (enabled && p?.isConnected) select(p);
    });
    window.addEventListener('resize', place);
    return available => {
        enabled = available;
        if (!enabled || (target && !target.isConnected)) hover.reset();
        else if (target) place();
    };
}
