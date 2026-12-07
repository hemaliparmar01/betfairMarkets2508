"""Evaluate live pipeline evidence; never mutate data or weaken visibility filters."""


def recovered_sample(data, previous_pending=None):
    market = data.get('market_activity', {})
    if market.get('feed_health', {}).get('prematch', {}).get('state') != 'live':
        return False
    reasons = market.get('visibility_reasons', {})
    fresh_books = sum(reasons.get(key, 0) for key in ('visible', 'minimum_size', 'size_ratio'))
    if fresh_books <= 0:
        return False
    inbox = data.get('active_inboxes', {}).get('football', {})
    pending = inbox.get('pending_deliveries')
    if not isinstance(pending, int) or inbox.get('lower_bound'):
        return False
    if previous_pending is not None and pending > previous_pending:
        return False
    age = (data.get('processing', {}).get('football') or {}).get('input_seconds_old')
    return pending == 0 or isinstance(age, (int, float)) and age <= 30


def bottleneck(data):
    row = data.get('processing', {}).get('football') or {}
    phases = row.get('processing_phases') or {}
    if phases:
        largest = max(phases, key=phases.get)
        if phases[largest] >= (row.get('batch_read_ms') or 0):
            return largest
    read = row.get('batch_read_ms')
    process = row.get('processing_ms')
    if read is None or process is None:
        return 'phase_metrics_unavailable'
    return 'inbox_read_and_chunk_preparation' if read > process else 'quote_processing_and_cache_write'
