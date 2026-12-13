/** Merge moving pagination pages without duplicating a market already rendered. */
export function mergeMarketPage(previous, incoming) {
    const rows = new Map(previous.map(event => [String(event.id), event]));
    for (const event of incoming) rows.set(String(event.id), event);
    return [...rows.values()];
}
export function marketPipelineState(feed, processing = {}, now = Date.now() / 1000) {
    if (feed?.state !== 'live') return 'disconnected';
    const session = Number(feed.session);
    const completed = Number(processing.completed_at);
    const received = Number(processing.received_at);
    if (session > 0 && (!(completed >= session) || !(received >= session))) return 'synchronizing';
    if (completed > 0 && now - completed < 90 && Number(processing.queue_delay_ms) > 75000) return 'delayed';
    return 'live';
}

/** Fixture identities are a recovery placeholder, never an executable/active quote. */
export function waitingMarketFixtures(fixtures, pipeline, visibleCount, now, startSeconds = 0) {
    if (visibleCount > 0 || !['synchronizing', 'delayed', 'disconnected'].includes(pipeline)) return [];
    const minimum = ({ 1200: 600, 1800: 1200, 3600: 1800, 7200: 3600, 10800: 7200, 21600: 10800 })[startSeconds] || 0;
    return fixtures.filter(fixture => Number.isFinite(fixture.timestamp) && fixture.timestamp > now + minimum
        && fixture.timestamp <= now + Math.min(startSeconds || 172800, 172800)).slice(0, 20);
}
