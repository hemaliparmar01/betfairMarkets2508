<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class MatchScenarioWriter
{
    public function ready(): bool
    {
        $key = config('match_scenarios.anthropic_key');

        return is_string($key) && trim($key) !== '';
    }

    public const HYBRID_INSTRUCTIONS = 'Return the response in JSON format. For all text-based fields (scenario labels, reasons, risk, change_note), provide both ka and en in the same response. For string fields use {"ka": "ქართული ტექსტი", "en": "English text"}; reasons must be {"ka": ["ქართული მიზეზი"], "en": ["English reason"]}. Ensure Georgian text is natural and analytical and English text is professional. Every Georgian label, reason, risk and change note must contain Georgian text, rather than English copies. Write 2 to 4 concise reasons per language. Copy level, leading_side, main_scenario.market/pick, alternative_scenario.market/pick, data_gaps and level_changed exactly from output_contract. Add bilingual labels only to the supplied selections; never invent or change a selection. Keep null scenarios null. If level_changed is true, explain previous_level -> level in a bilingual change_note; otherwise change_note must be null. Do not return separate top-level en/ka objects. Never treat missing data as zero or claim unavailable Pinnacle history is confirmed.';

    public const CARD_WRITING_INSTRUCTIONS = 'User-facing writing policy: this overrides any earlier instruction to quote actual numbers, explain provider movements or narrate level changes. Keep all odds, volume percentages, thresholds, provider comparisons and A–F rule checks internal. In scenario labels, reasons, risk and change_note, do not mention Betfair, Pinnacle, odds rising/dropping, raw prices, money amounts, percentages, arrows, rule conditions or internal mechanics. Describe the supplied main and alternative selections in clear match terms: which team is favored, a draw possibility, or the supplied goals/BTTS scenario. Write 2 to 4 short reasons as cautious match-outlook statements, without inventing tactics, form, player news or causes. State the confidence/risk qualitatively, consistent with the computed level and data limitations; never invent a probability or imply certainty. When evidence is unclear or a scenario is null, say the match outlook is unclear rather than inventing an outcome. A missing alternative must remain null. For change_note describe how the match outlook or risk changed, without listing level transitions or rule checks. Keep existing level and scenario identifiers unchanged. Apply this policy equally to natural Georgian and professional English. The supplied D2 risk text remains mandatory.';

    public function write(array $evidence, array $decision, string $prompt, ?string $previousLevel = null): array
    {
        $contract = $this->outputContract($evidence, $decision, $previousLevel);
        $versionFive = ($decision['rule_version'] ?? 1) >= 5;
        if (! $versionFive && (($decision['rule_version'] ?? 1) >= 2 || in_array($decision['level'], ['D1', 'D2'], true))) {
            $prompt .= "\n\n".MatchScenarioRules::PROMPT;
        }
        $prompt .= "\n\n".($versionFive
            ? 'Transport contract: copy the server-computed level, leading_side, scenario market/pick identifiers, data_gaps and level_changed exactly from output_contract. Both scenarios are required. Add natural ka/en labels. Reasons are 2–3 concise conclusions per language; the no-raw-numbers rule takes precedence over numerical examples. Do not invent team form, tactics, news, prices or histories. Missing data stays missing and increases risk, never confirms a movement. Explain a changed outlook in change_note only when level_changed is true; otherwise return null. Keep the A–F level even when incomplete evidence requires a provisional scenario. A server-confirmed strong Totals override takes precedence over default examples for D1/E/C/N. The final strict D2/D3 instruction takes precedence over conflicting Totals paragraphs: D2/D3 main must be Draw or Under 2.5, never a favorite win, Over or BTTS. Team names and goals lines in labels are allowed; do not recite volume percentages or odds prices.'
            : self::HYBRID_INSTRUCTIONS."\n\n".self::CARD_WRITING_INSTRUCTIONS);
        $input = json_encode(['languages' => ['ka', 'en'], 'evidence' => $evidence, 'computed_decision' => $decision,
            'previous_level' => $previousLevel, 'public_trap_warning' => ! $versionFive && $decision['level'] === 'D2' ? MatchScenarioRules::PUBLIC_TRAP_RISK : null, 'output_contract' => $contract], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $schema = $this->schema(! $versionFive && $decision['level'] === 'D2', $versionFive);
        $result = $this->request($input, $prompt, $schema);
        $content = $result['content'];
        $this->validateContent($content, $contract, $versionFive);

        return $result;
    }

    public function request(string $input, string $prompt, array $schema): array
    {
        $fallback = false;
        try {
            $response = Http::connectTimeout(5)->timeout(20)->withHeaders(['x-api-key' => config('match_scenarios.anthropic_key'), 'anthropic-version' => '2023-06-01'])
                ->post('https://api.anthropic.com/v1/messages', ['model' => config('match_scenarios.anthropic_model'), 'max_tokens' => 4000,
                    'system' => $prompt, 'messages' => [['role' => 'user', 'content' => $input]],
                    'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema]]]);
            $fallback = $response->serverError() || $response->status() === 429;
        } catch (ConnectionException) {
            $fallback = true;
        }
        if ($fallback) {
            if (! config('match_scenarios.openai_key')) {
                throw new RuntimeException('provider_unavailable');
            }
            $response = Http::connectTimeout(5)->timeout(20)->withToken(config('match_scenarios.openai_key'))
                ->post('https://api.openai.com/v1/responses', ['model' => config('match_scenarios.openai_model'), 'store' => false,
                    'instructions' => $prompt, 'input' => $input, 'max_output_tokens' => 4000,
                    'text' => ['format' => ['type' => 'json_schema', 'name' => 'market_view', 'strict' => true, 'schema' => $schema]]]);
            if (! $response->successful() || $response->json('status') !== 'completed') {
                throw new RuntimeException('fallback_unavailable');
            }
            $texts = [];
            foreach ($response->json('output', []) as $message) {
                foreach ($message['content'] ?? [] as $block) {
                    if (($block['type'] ?? null) === 'output_text') {
                        $texts[] = $block['text'];
                    }
                }
            }
            $text = implode('', $texts);
        } else {
            if (! $response->successful()) {
                throw new RuntimeException('provider_http_'.$response->status());
            }
            if ($response->json('stop_reason') !== 'end_turn') {
                throw new RuntimeException('provider_invalid_response');
            }
            $text = implode('', array_column(array_filter($response->json('content', []), static fn (array $block): bool => ($block['type'] ?? '') === 'text'), 'text'));
        }
        $content = json_decode($text, true);
        if (! is_array($content)) {
            throw new RuntimeException('invalid_content');
        }

        return ['content' => $content, 'provider' => $fallback ? 'openai' : 'anthropic'];
    }

    private function outputContract(array $evidence, array $decision, ?string $previousLevel): array
    {
        $positions = array_filter($evidence['markets']['match'] ?? [], static fn (array $row): bool => is_numeric($row['volume_pct'] ?? null));
        uasort($positions, static fn (array $a, array $b): int => $b['volume_pct'] <=> $a['volume_pct']);
        $sides = ['home' => '1', 'draw' => 'X', 'away' => '2'];
        $scenario = static function (?array $selection) use ($sides, $decision): ?array {
            if ($selection === null) {
                return null;
            }
            $market = $selection['market'];
            $pick = $selection['selection'];

            return ['market' => $market === 'match' ? '1X2' : ($market === 'btts' ? 'BTTS' : ($market === 'double_chance' ? 'DOUBLE_CHANCE' : 'OU_'.$market)),
                'pick' => $sides[$pick] ?? (($decision['rule_version'] ?? 1) >= 5 ? strtoupper($pick) : ucfirst($pick))];
        };

        return ['level' => $decision['level'], 'leading_side' => $sides[array_key_first($positions)] ?? null,
            'main_scenario' => $scenario($decision['main'] ?? null), 'alternative_scenario' => $scenario($decision['alternative'] ?? null),
            'data_gaps' => array_values($evidence['data_gaps'] ?? []),
            'level_changed' => $previousLevel === null ? null : $previousLevel !== $decision['level']];
    }

    private function validateContent(array $content, array $contract, bool $versionFive = false): void
    {
        $keys = ['level', 'leading_side', 'main_scenario', 'alternative_scenario', 'reasons', 'risk', 'data_gaps', 'level_changed', 'change_note'];
        $rules = ['reasons' => ['required', 'array:ka,en'], 'risk' => ['required', 'array:ka,en'],
            'data_gaps' => ['present', 'array'], 'data_gaps.*' => ['string'],
            'main_scenario' => ['present', 'nullable', 'array:market,pick,label'],
            'alternative_scenario' => ['present', 'nullable', 'array:market,pick,label'],
            'change_note' => ['present', 'nullable', 'array:ka,en']];
        foreach (['en', 'ka'] as $locale) {
            $rules['reasons.'.$locale] = ['required', 'array', 'min:2', $versionFive ? 'max:3' : 'max:4'];
            $rules['reasons.'.$locale.'.*'] = ['required', 'string', 'max:500'];
            $rules['risk.'.$locale] = ['required', 'string', 'max:500'];
            foreach (['main_scenario', 'alternative_scenario'] as $field) {
                if ($contract[$field] !== null) {
                    $rules[$field.'.label'] = ['required', 'array:ka,en'];
                    $rules[$field.'.label.'.$locale] = ['required', 'string', 'max:200'];
                }
            }
            if ($contract['level_changed'] === true) {
                $rules['change_note.'.$locale] = ['required', 'string', 'max:500'];
            }
        }
        if (array_diff(array_keys($content), $keys) !== [] || array_diff($keys, array_keys($content)) !== []
            || Validator::make($content, $rules)->fails()) {
            throw new RuntimeException('invalid_content');
        }
        foreach (['level', 'leading_side', 'data_gaps', 'level_changed'] as $field) {
            if ($content[$field] !== $contract[$field]) {
                throw new RuntimeException('decision_mismatch');
            }
        }
        foreach (['main_scenario', 'alternative_scenario'] as $field) {
            if ($contract[$field] === null ? $content[$field] !== null
                : ! is_array($content[$field]) || ($content[$field]['market'] ?? null) !== $contract[$field]['market'] || ($content[$field]['pick'] ?? null) !== $contract[$field]['pick']) {
                throw new RuntimeException('decision_mismatch');
            }
        }
        if (! $versionFive && $contract['level'] === 'D2') {
            foreach (MatchScenarioRules::PUBLIC_TRAP_RISK as $locale => $warning) {
                if ($content['risk'][$locale] !== $warning) {
                    throw new RuntimeException('invalid_content');
                }
            }
        }
        if ($contract['level_changed'] !== true && $content['change_note'] !== null) {
            throw new RuntimeException('invalid_content');
        }
        foreach (['en', 'ka'] as $locale) {
            $texts = [...$content['reasons'][$locale], $content['risk'][$locale]];
            foreach (['main_scenario', 'alternative_scenario'] as $field) {
                if ($content[$field] !== null) {
                    $texts[] = $content[$field]['label'][$locale];
                }
            }
            if ($content['change_note'] !== null) {
                $texts[] = $content['change_note'][$locale];
            }
            foreach ($texts as $text) {
                if (($locale === 'ka' && ! preg_match('/\p{Georgian}/u', $text))
                    || ($locale === 'en' && (! preg_match('/\p{Latin}/u', $text) || preg_match('/\p{Georgian}/u', $text)))) {
                    throw new RuntimeException('invalid_localization');
                }
            }
        }
        if (preg_match('/\b(?:AI|artificial intelligence|predictions?|guaranteed)\b|ხელოვნური ინტელექტ/iu', json_encode($content, JSON_UNESCAPED_UNICODE))) {
            throw new RuntimeException('invalid_content');
        }
    }

    private function schema(bool $publicTrap = false, bool $versionFive = false): array
    {
        $localized = ['type' => 'object', 'additionalProperties' => false, 'required' => ['ka', 'en'],
            'properties' => ['ka' => ['type' => 'string'], 'en' => ['type' => 'string']]];
        $risk = $localized;
        if ($publicTrap) {
            foreach (MatchScenarioRules::PUBLIC_TRAP_RISK as $locale => $warning) {
                $risk['properties'][$locale]['enum'] = [$warning];
            }
        }
        $selection = ['anyOf' => [['type' => 'null'], ['type' => 'object', 'additionalProperties' => false,
            'required' => ['market', 'pick', 'label'], 'properties' => ['market' => ['type' => 'string'], 'pick' => ['type' => 'string'], 'label' => $localized]]]];
        if ($versionFive) {
            $selection = $selection['anyOf'][1];
        }
        $reasonItems = ['type' => 'array', 'items' => ['type' => 'string']];
        if ($versionFive) {
            $reasonItems += ['minItems' => 2, 'maxItems' => 3];
        }
        $properties = ['level' => ['type' => 'string', 'enum' => ['A', 'B', 'C', 'D', 'D1', 'D2', 'D3', 'E', 'F', 'N']],
            'leading_side' => ['anyOf' => [['type' => 'string', 'enum' => ['1', 'X', '2']], ['type' => 'null']]],
            'main_scenario' => $selection, 'alternative_scenario' => $selection,
            'reasons' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['ka', 'en'],
                'properties' => ['ka' => $reasonItems, 'en' => $reasonItems]],
            'risk' => $risk, 'data_gaps' => ['type' => 'array', 'items' => ['type' => 'string']],
            'level_changed' => ['anyOf' => [['type' => 'boolean'], ['type' => 'null']]], 'change_note' => ['anyOf' => [['type' => 'null'], $localized]]];

        return ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($properties), 'properties' => $properties];
    }
}
