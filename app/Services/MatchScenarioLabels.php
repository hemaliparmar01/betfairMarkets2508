<?php

namespace App\Services;

class MatchScenarioLabels
{
    public const GEORGIAN_BTTS_YES = 'ორივე გუნდი გაიტანს - კი';

    public const WRITING_INSTRUCTION = 'Georgian scenario wording: use კი for Yes, never დიახ. For BTTS Yes, use the exact ka label "ორივე გუნდი გაიტანს - კი" in both main and alternative scenarios. Keep English labels and selection identifiers unchanged.';

    public static function localized(?array $scenario, ?array $decision, string $locale, string $fallback = '—'): string
    {
        $market = strtoupper($scenario['market'] ?? $decision['market'] ?? '');
        $pick = strtoupper($scenario['pick'] ?? $decision['selection'] ?? '');
        if ($locale === 'ka' && $market === 'BTTS' && $pick === 'YES') {
            return self::GEORGIAN_BTTS_YES;
        }

        return $scenario['label'][$locale] ?? $fallback;
    }
}
