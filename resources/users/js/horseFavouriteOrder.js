export function horseFavouriteRanks(runners, requireOpening = true) {
    const monitored = requireOpening ? runners.filter(runner => Number(runner.initialBackOdds) > 1) : runners;
    const prices = [...new Set(monitored.map(runner => Math.round(Number(runner.currentBackOdds) * 100)).filter(price => price > 0))].sort((a, b) => a - b).slice(0, 3);
    return Object.fromEntries(runners.map(runner => [String(runner.runnerId), !requireOpening || Number(runner.initialBackOdds) > 1 ? prices.indexOf(Math.round(Number(runner.currentBackOdds) * 100)) + 1 : 0]));
}

export function orderHorseFavourites(runners, ranks) {
    return [...runners].sort((first, second) => ((ranks[String(first.runnerId)] || Infinity) - (ranks[String(second.runnerId)] || Infinity))
        || Number(first.sortPriority ?? 0) - Number(second.sortPriority ?? 0));
}
