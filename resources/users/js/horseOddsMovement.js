export function analyzeHorseChange(previous, current) {
    if (!(previous > 0 && current > 0)) return { direction: 'flat', magnitude: 'tiny', pct: 0, arrow: '' };
    const diff = current - previous;
    const pct = Number((diff / previous * 100).toFixed(8));
    const absolute = Math.abs(pct);
    const direction = diff > 0.001 ? 'up' : diff < -0.001 ? 'down' : 'flat';
    const magnitude = absolute >= 8 ? 'sharp' : absolute >= 5 ? 'large' : absolute >= 3 ? 'medium' : absolute >= 1 ? 'small' : 'tiny';
    const arrow = direction === 'flat' || absolute < 0.1 ? '' : direction === 'up' ? (absolute >= 5 ? '↑↑' : '↑') : (absolute >= 5 ? '↓↓' : '↓');
    return { direction, magnitude, pct, arrow };
}

export function horseOddsMovement(runner, side = 'back') {
    const current = Number(side === 'back' ? runner?.currentBackOdds ?? runner?.backOdds : runner?.layOdds);
    const baseline = [
        runner?.estimated_pressure?.[`baseline_${side}_odds`],
        side === 'back' ? runner?.initialBackOdds : runner?.initialLayOdds,
        side === 'back' ? runner?.previousBackOdds : runner?.previousLayOdds,
    ].map(Number).find(value => Number.isFinite(value) && value > 1);
    return { ...analyzeHorseChange(baseline, current), baseline, current };
}
