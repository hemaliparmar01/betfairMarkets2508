const rowSelector = '[data-runner-id], tr[data-id], [data-match-id], [data-alert-key]';

// Keep the reader on the same visible row when a live list changes order or size.
// Synchronous restoration cannot race a later wheel/touch event.
export function preserveLiveLayout(root, update, { reserveRows = false, view = globalThis.window } = {}) {
    if (!root || !view) return update();
    const rows = [...root.querySelectorAll(rowSelector)];
    const anchors = [];
    const heights = new Map();
    const width = root.getBoundingClientRect().width;
    if (reserveRows) {
        for (const row of rows) {
            if (row.dataset.liveLayoutWidth !== String(width)) row.style.minHeight = '';
        }
    }
    for (const row of rows) {
        if (row.hidden) continue;
        const rect = row.getBoundingClientRect();
        if (reserveRows) heights.set(row, rect.height);
        if (rect.height > 0 && rect.bottom > 0 && rect.top < view.innerHeight) anchors.push([row, rect.top]);
    }
    const scrollLeft = root.scrollLeft;
    const scrollTop = root.scrollTop;
    try {
        return update();
    } finally {
        if (reserveRows) {
            const sizes = [...root.querySelectorAll(rowSelector)].map(row => [row, Math.ceil(Math.max(heights.get(row) ?? 0, row.getBoundingClientRect().height))]);
            for (const [row, height] of sizes) {
                row.style.minHeight = `${height}px`;
                row.dataset.liveLayoutWidth = String(width);
            }
        }
        root.scrollLeft = scrollLeft;
        root.scrollTop = scrollTop;
        const anchor = anchors.find(([row]) => root.contains(row) && !row.hidden && row.getBoundingClientRect().height > 0);
        if (anchor) {
            const shift = anchor[0].getBoundingClientRect().top - anchor[1];
            if (Math.abs(shift) > 0.5) view.scrollBy({ top: shift, left: 0, behavior: 'instant' });
        }
    }
}
