<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\DamageReport;
use App\Models\IncidentLocation;
use App\Services\DecisionTreeRecommendationService;
use App\Services\OllamaRecommendationService;
use App\Services\SystemSettingService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OllamaRecommendationServiceTest extends TestCase
{
    private array $original;

    private DamageReport $report;

    private OllamaRecommendationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ollama' => [
            'mode' => 'local',
            'enabled' => true, 'base_url' => 'http://127.0.0.1:11434/',
            'model' => 'my-installed-model:custom', 'timeout' => 17, 'connect_timeout' => 2,
        ]]);
        Http::preventStrayRequests();
        $this->original = [
            'food_packs' => 3, 'medicine_kits' => 2, 'cash_assistance' => 1500.0,
            'basis' => 'Original decision-tree explanation.', 'source' => 'decision_tree',
            'inputs' => [
                'affected_families' => 1, 'household_members' => 5,
                'severity_counts' => ['minor' => 0, 'moderate' => 0, 'severe' => 1],
                'damage_severity' => 'severe', 'output_scope' => 'full_assistance', 'medical_needs' => true,
            ],
        ];
        $this->report = new DamageReport(['disaster_type' => 'Flood', 'description' => 'Synthetic test report.', 'affected_structures' => 1]);
        $location = new IncidentLocation;
        $location->setRelation('barangay', new Barangay(['barangay_name' => 'Test barangay']));
        $this->report->setRelation('location', $location)->setRelation('affectedFamilyRecords', new Collection);
        $tree = Mockery::mock(DecisionTreeRecommendationService::class);
        $tree->shouldReceive('generate')->once()->with($this->report)->andReturn($this->original);
        $settings = Mockery::mock(SystemSettingService::class);
        $settings->shouldReceive('boolean')->with('recommendation_use_ollama_assistance')->andReturn(true);
        $this->service = new OllamaRecommendationService($tree, $settings);
    }

    public function test_backend_calls_the_configured_local_model_without_an_api_key(): void
    {
        Http::fake(function (Request $request, array $options) {
            $this->assertSame(17, $options['timeout']);
            $this->assertSame(2, $options['connect_timeout']);

            return Http::response(['done' => true, 'response' => json_encode([
                'food_packs' => 99, 'medicine_kits' => 3, 'cash_assistance' => 1600,
                'basis' => 'Local model explanation.',
            ])]);
        });

        $result = $this->service->generate($this->report);

        $this->assertSame('ollama', $result['source']);
        $this->assertSame(3, $result['food_packs']);
        $this->assertSame(3, $result['medicine_kits']);
        $this->assertSame(1600.0, $result['cash_assistance']);
        $this->assertSame('refined', $result['ai_refinement']['status']);
        $this->assertSame('my-installed-model:custom', $result['ai_refinement']['model']);
        $this->assertSame($this->original['inputs'], $result['inputs']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://127.0.0.1:11434/api/generate'
            && $request['model'] === 'my-installed-model:custom' && $request['stream'] === false
            && $request['format'] === 'json' && str_contains($request['prompt'], 'Food packs: 3')
            && ! $request->hasHeader('Authorization') && ! $request->hasHeader('x-api-key'));
    }

    public function test_cloud_requests_use_server_credentials_and_never_local_ollama(): void
    {
        $this->configureCloud();
        Http::fake(function (Request $request, array $options) {
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(17, $options['timeout']);
            $this->assertSame(2, $options['connect_timeout']);
            $this->assertSame('https://cloud.example.test/api/generate', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer server-test-secret'));
            $this->assertSame('cloud-test-model', $request['model']);
            $this->assertFalse($request['stream']);
            $this->assertArrayNotHasKey('format', $request->data());

            return Http::response(['done' => true, 'response' => json_encode([
                'food_packs' => 99, 'medicine_kits' => 3, 'cash_assistance' => 1600,
                'basis' => 'Cloud refinement explanation.',
            ])]);
        });

        $result = $this->service->generate($this->report);
        $this->assertSame('refined', $result['ai_refinement']['status']);
        $this->assertSame('ollama_cloud', $result['ai_refinement']['provider']);
        $this->assertSame('ollama', $result['source']);
        $this->assertSame(3, $result['food_packs']);
        $this->assertSame(3, $result['medicine_kits']);
        $this->assertSame(1600.0, $result['cash_assistance']);
        $this->assertStringNotContainsString('server-test-secret', json_encode($result));
        $this->assertStringNotContainsString('cloud.example.test', json_encode($result));
        Http::assertSentCount(1);
    }

    public function test_local_requests_never_send_the_cloud_key(): void
    {
        config(['services.ollama.api_key' => 'server-test-secret']);
        Http::fake(['*' => Http::response(['done' => true, 'response' => json_encode([
            'food_packs' => 3, 'medicine_kits' => 2, 'cash_assistance' => 1500, 'basis' => 'Local result.',
        ])])]);
        $result = $this->service->generate($this->report);
        $this->assertSame('ollama_local', $result['ai_refinement']['provider']);
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('Authorization'));
    }

    public static function cloudFailures(): array
    {
        return [
            'unauthorized' => [401, ['error' => 'server-test-secret'], 'authentication_failed'],
            'forbidden model' => [403, ['error' => 'denied'], 'authentication_failed'],
            'no credits' => [402, ['error' => 'no balance'], 'usage_limit'],
            'rate limited' => [429, ['error' => 'limit exceeded'], 'usage_limit'],
            'provider failure' => [503, ['error' => 'server-test-secret'], 'http_error'],
            'model missing' => [404, ['error' => 'model not found'], 'model_not_found'],
            'invalid response' => [200, ['done' => true, 'response' => 'not JSON'], 'invalid_response'],
            'incomplete response' => [200, ['done' => false, 'response' => '{}'], 'invalid_response'],
            'completion marker missing' => [200, ['response' => '{}'], 'invalid_response'],
        ];
    }

    #[DataProvider('cloudFailures')]
    public function test_cloud_failure_preserves_original_without_leaking_credentials(int $status, array $body, string $reason): void
    {
        $this->configureCloud();
        Http::fake(['*' => Http::response($body, $status)]);
        $result = $this->service->generate($this->report);
        $this->assertOriginal($result, $reason);
        $this->assertSame('ollama_cloud', $result['ai_refinement']['provider']);
        $this->assertStringNotContainsString('server-test-secret', json_encode($result));
        Http::assertSentCount(1);
    }

    public function test_cloud_connection_timeout_preserves_original_without_trying_the_pc(): void
    {
        $this->configureCloud();
        Http::fake(function (Request $request) {
            $this->assertSame('https://cloud.example.test/api/generate', $request->url());
            throw new ConnectionException('server-test-secret request timed out');
        });
        $result = $this->service->generate($this->report);
        $this->assertOriginal($result, 'connection_failed');
        $this->assertStringNotContainsString('server-test-secret', json_encode($result));
    }

    public static function missingCloudConfiguration(): array
    {
        return [
            'missing key' => ['api_key', '', 'api_key_not_configured'],
            'missing model' => ['model', '', 'model_not_configured'],
            'plain HTTP' => ['base_url', 'http://cloud.example.test', 'invalid_cloud_url'],
            'PC loopback' => ['base_url', 'https://127.0.0.1:11434', 'invalid_cloud_url'],
            'unsupported mode' => ['mode', 'unknown', 'invalid_mode'],
        ];
    }

    #[DataProvider('missingCloudConfiguration')]
    public function test_incomplete_or_unsafe_cloud_configuration_never_sends_credentials(string $key, string $value, string $reason): void
    {
        $this->configureCloud();
        config(['services.ollama.'.$key => $value]);
        Http::fake();
        $this->assertOriginal($this->service->generate($this->report), $reason);
        Http::assertNothingSent();
    }

    private function configureCloud(): void
    {
        config([
            'services.ollama.mode' => 'cloud', 'services.ollama.base_url' => 'https://cloud.example.test',
            'services.ollama.api_key' => 'server-test-secret', 'services.ollama.model' => 'cloud-test-model',
        ]);
    }

    public static function unavailableResponses(): array
    {
        return [
            'server error' => [500, ['error' => 'internal failure'], 'http_error'],
            'missing model' => [404, ['error' => 'model custom not found'], 'model_not_found'],
            'missing endpoint' => [404, [], 'http_error'],
            'API error with HTTP 200' => [200, ['error' => 'generation failed'], 'invalid_response'],
            'invalid JSON' => [200, ['response' => 'not json'], 'invalid_response'],
            'missing recommendation fields' => [200, ['response' => '{}'], 'invalid_response'],
            'wrong numeric types' => [200, ['response' => '{"food_packs":1,"medicine_kits":"many","cash_assistance":1,"basis":"test"}'], 'invalid_response'],
            'negative amount' => [200, ['response' => '{"food_packs":1,"medicine_kits":1,"cash_assistance":-1,"basis":"test"}'], 'invalid_response'],
            'invalid explanation' => [200, ['response' => '{"food_packs":1,"medicine_kits":1,"cash_assistance":1,"basis":[]}'], 'invalid_response'],
            'unfinished generation' => [200, ['done' => false, 'response' => '{"food_packs":1,"medicine_kits":1,"cash_assistance":1,"basis":"test"}'], 'invalid_response'],
        ];
    }

    #[DataProvider('unavailableResponses')]
    public function test_invalid_or_failed_responses_preserve_the_entire_original(int $status, array $body, string $reason): void
    {
        Http::fake(['*' => Http::response($body, $status)]);
        $this->assertOriginal($this->service->generate($this->report), $reason);
    }

    public function test_connection_failure_or_timeout_preserves_the_entire_original(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused or request timed out.'));
        $this->assertOriginal($this->service->generate($this->report), 'connection_failed');
        Http::assertSentCount(0);
    }

    public function test_missing_model_configuration_does_not_assume_or_download_a_model(): void
    {
        config(['services.ollama.model' => '']);
        Http::fake();
        $this->assertOriginal($this->service->generate($this->report), 'model_not_configured');
        Http::assertNothingSent();
    }

    public function test_invalid_server_url_falls_back_without_sending_a_request(): void
    {
        config(['services.ollama.base_url' => 'file:///private/path']);
        Http::fake();
        $this->assertOriginal($this->service->generate($this->report), 'invalid_url');
        Http::assertNothingSent();
    }

    public function test_explicitly_disabled_refinement_keeps_the_original_and_reports_disabled(): void
    {
        config(['services.ollama.enabled' => false]);
        Http::fake();
        $result = $this->service->generate($this->report);
        $this->assertSame($this->original, Arr::except($result, ['ai_refinement']));
        $this->assertSame('disabled', $result['ai_refinement']['status']);
        Http::assertNothingSent();
    }

    private function assertOriginal(array $result, string $reason): void
    {
        $this->assertSame($this->original, Arr::except($result, ['ai_refinement']));
        $this->assertSame('unavailable', $result['ai_refinement']['status']);
        $this->assertSame($reason, $result['ai_refinement']['reason']);
        $this->assertStringContainsString('AI refinement unavailable', $result['ai_refinement']['message']);
    }
}
