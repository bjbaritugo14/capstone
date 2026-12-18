<?php

namespace App\Services;

use App\Models\DamageReport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

class OllamaRecommendationService
{
    public function __construct(
        protected DecisionTreeRecommendationService $decisionTree,
        protected SystemSettingService $settings,
    ) {}

    public function generate(DamageReport $report): array
    {
        $fallback = $this->decisionTree->generate($report);

        if (! config('services.ollama.enabled', true)
            || ! $this->settings->boolean('recommendation_use_ollama_assistance')) {
            return $this->fallback($fallback, 'disabled', 'AI refinement is disabled. The original decision-tree recommendation was used.', 'disabled');
        }

        $baseUrl = rtrim(trim((string) config('services.ollama.base_url')), '/');
        $mode = config('services.ollama.mode', 'local');
        if (! in_array($mode, ['local', 'cloud'], true)) {
            return $this->fallback($fallback, 'invalid_mode', 'AI refinement unavailable: configure Ollama in local or cloud mode. The original decision-tree recommendation was used.');
        }
        $cloud = $mode === 'cloud';
        $apiKey = trim((string) config('services.ollama.api_key'));
        if ($cloud && $apiKey === '') {
            return $this->fallback($fallback, 'api_key_not_configured', 'AI refinement unavailable: the Ollama Cloud API key is not configured on the server. The original decision-tree recommendation was used.');
        }
        $model = trim((string) config('services.ollama.model'));
        if ($model === '') {
            $message = $cloud
                ? 'AI refinement unavailable: configure an Ollama Cloud model accessible to your account using OLLAMA_MODEL.'
                : 'AI refinement unavailable: choose an installed local model with OLLAMA_MODEL.';

            return $this->fallback($fallback, 'model_not_configured', $message.' The original decision-tree recommendation was used.');
        }
        $url = parse_url($baseUrl);
        if (! is_array($url) || ! in_array($url['scheme'] ?? '', ['http', 'https'], true)
            || empty($url['host']) || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])) {
            return $this->fallback($fallback, 'invalid_url', 'AI refinement unavailable: OLLAMA_BASE_URL must be a valid HTTP or HTTPS server URL. The original decision-tree recommendation was used.');
        }
        if ($cloud && ($url['scheme'] !== 'https' || in_array(strtolower($url['host']), ['localhost', '127.0.0.1', '[::1]', '::1'], true))) {
            return $this->fallback($fallback, 'invalid_cloud_url', 'AI refinement unavailable: Ollama Cloud requires a remote HTTPS server URL. The original decision-tree recommendation was used.');
        }

        try {
            $timeout = max(1, (int) config('services.ollama.timeout', 30));
            $client = Http::acceptJson()->asJson()
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(min($timeout, max(1, (int) config('services.ollama.connect_timeout', 3))))
                ->timeout($timeout);
            $body = [
                'model' => $model,
                'prompt' => $this->prompt($report, $fallback),
                'stream' => false,
            ];
            if ($cloud) {
                $client->withToken($apiKey);
            } else {
                // Ollama Cloud currently does not support the format parameter.
                $body['format'] = 'json';
            }
            $response = $client->post($baseUrl.'/api/generate', $body);

            if ($cloud && in_array($response->status(), [401, 403], true)) {
                return $this->fallback($fallback, 'authentication_failed', 'AI refinement unavailable: Ollama Cloud rejected the server credentials or model access. The original decision-tree recommendation was used.');
            }
            if ($cloud && in_array($response->status(), [402, 429], true)) {
                return $this->fallback($fallback, 'usage_limit', 'AI refinement unavailable: the Ollama Cloud account has reached a usage or credit limit. The original decision-tree recommendation was used.');
            }
            if ($response->status() === 404 && str_contains(strtolower((string) $response->json('error')), 'model')) {
                $message = $cloud
                    ? 'AI refinement unavailable: the configured model is not available in Ollama Cloud. Check OLLAMA_MODEL and your account access.'
                    : 'AI refinement unavailable: the configured Ollama model is not installed. Check ollama list and OLLAMA_MODEL.';

                return $this->fallback($fallback, 'model_not_found', $message.' The original decision-tree recommendation was used.');
            }
            if (! $response->successful()) {
                return $this->fallback($fallback, 'http_error', 'AI refinement unavailable: Ollama returned an HTTP error. The original decision-tree recommendation was used.');
            }

            $text = $response->json('response');
            $payload = is_string($text) ? json_decode($text, true) : null;
            if ($response->json('error') !== null || $response->json('done') === false
                || ($cloud && $response->json('done') !== true)
                || ! $this->validPayload($payload)) {
                return $this->fallback($fallback, 'invalid_response', 'AI refinement unavailable: Ollama returned an incomplete or invalid recommendation. The original decision-tree recommendation was used.');
            }

            return [
                'food_packs' => $fallback['food_packs'],
                'medicine_kits' => $fallback['inputs']['medical_needs']
                    ? max(0, (int) ($payload['medicine_kits'] ?? $fallback['medicine_kits']))
                    : 0,
                'cash_assistance' => max(0, (float) ($payload['cash_assistance'] ?? $fallback['cash_assistance'])),
                'basis' => $fallback['basis'].' Ollama refinement: '.(string) ($payload['basis'] ?? 'No additional explanation provided.'),
                'source' => 'ollama',
                'inputs' => $fallback['inputs'],
                'ai_refinement' => [
                    'status' => 'refined',
                    'reason' => null,
                    'message' => $cloud ? 'AI refinement completed using Ollama Cloud.' : 'AI refinement completed using local Ollama.',
                    'provider' => $cloud ? 'ollama_cloud' : 'ollama_local',
                    'model' => $model,
                ],
            ];
        } catch (ConnectionException) {
            return $this->fallback($fallback, 'connection_failed', 'AI refinement unavailable: the backend could not reach Ollama or the request timed out. The original decision-tree recommendation was used.');
        } catch (Throwable) {
            return $this->fallback($fallback, 'request_failed', 'AI refinement unavailable: the Ollama request could not be completed. The original decision-tree recommendation was used.');
        }
    }

    private function fallback(array $original, string $reason, string $message, string $status = 'unavailable'): array
    {
        return [...$original, 'ai_refinement' => [
            'status' => $status,
            'reason' => $reason,
            'message' => $message,
            'model' => trim((string) config('services.ollama.model')) ?: null,
            'provider' => config('services.ollama.mode', 'local') === 'cloud' ? 'ollama_cloud' : 'ollama_local',
        ]];
    }

    private function validPayload(mixed $payload): bool
    {
        return is_array($payload)
            && is_int($payload['food_packs'] ?? null) && $payload['food_packs'] >= 0
            && is_int($payload['medicine_kits'] ?? null) && $payload['medicine_kits'] >= 0
            && (is_int($payload['cash_assistance'] ?? null) || is_float($payload['cash_assistance'] ?? null))
            && is_finite((float) $payload['cash_assistance']) && $payload['cash_assistance'] >= 0
            && is_string($payload['basis'] ?? null) && trim($payload['basis']) !== '';
    }

    protected function prompt(DamageReport $report, array $base): string
    {
        $report->loadMissing(['location.barangay', 'affectedFamilyRecords']);

        $familyCount = $base['inputs']['affected_families'];
        $householdMembers = $base['inputs']['household_members'];
        $severityCounts = json_encode($base['inputs']['severity_counts']);
        $effectiveSeverity = $base['inputs']['damage_severity'];
        $outputScope = $base['inputs']['output_scope'];

        return <<<PROMPT
You are an MDRRMO and DSWD relief recommendation assistant for Matanao, Davao del Sur.

Return only valid JSON with these exact keys:
{
  "food_packs": integer,
  "medicine_kits": integer,
  "cash_assistance": number,
  "basis": "short explanation"
}

Use conservative, practical relief values. Base the recommendation on:
- Barangay: {$report->location?->barangay?->barangay_name}
- Disaster type: {$report->disaster_type}
- Effective severity: {$effectiveSeverity}
- Affected-family severity counts: {$severityCounts}
- Affected families: {$familyCount}
- Household members: {$householdMembers}
- Affected structures: {$report->affected_structures}
- Output scope: {$outputScope}
- Description: {$report->description}

Base Decision Tree result:
- Food packs: {$base['food_packs']}
- Medicine kits: {$base['medicine_kits']}
- Cash assistance: {$base['cash_assistance']}

Rules:
- Use the Decision Tree result as the baseline.
- food_packs must stay exactly {$base['food_packs']}.
- You may slightly adjust medicine_kits or cash_assistance only if the description clearly supports it.
- If medical-needs words are present, keep food_packs and cash_assistance from the Decision Tree baseline while preserving the medicine-kit increase.
- If medical-needs words are not present in the description, medicine_kits must be 0.
- Food packs are fixed by family rule: severe family = 3 packs; otherwise more than 8 household members = 3 packs; more than 4 household members = 2 packs; otherwise 1 pack.
- Medicine kits should increase for moderate or severe incidents only when medical-needs words are present.
- Cash assistance should increase with severity and affected structures.
- Do not include markdown.
PROMPT;
    }
}
