<?php

declare(strict_types=1);

namespace Tests\Feature\Pipeline;

use Illuminate\Support\Facades\Bus;
use Padosoft\ProductImageDiscovery\Jobs\ExtractCandidateSourcesJob;
use Padosoft\ProductImageDiscovery\Jobs\IngestProductImageDiscoveryJob;
use Padosoft\ProductImageDiscovery\Jobs\SearchProductImageJob;
use Padosoft\ProductImageDiscovery\Jobs\VerifyCandidateImageJob;
use Padosoft\ProductImageDiscovery\Models\ProductImageDiscoverySetting;
use Padosoft\ProductImageDiscovery\Services\Logging\ProductImageEventLogger;
use Padosoft\ProductImageDiscovery\Services\Storage\EloquentPipelineStore;
use Padosoft\ProductImageDiscovery\Tests\Support\ScriptedSearchProvider;
use Padosoft\ProductImageDiscovery\Tests\TestCase;

/**
 * The Acne Studios "Canada" scarf searched in production (Gescat request 207336, PID request 23):
 * the fixture holds what Tavily returned. Its generated image descriptions name the colors of the
 * scene ("pink woven label", "white background", "black bomber jacket"), while the color asked for,
 * "Oatmeal Melange", is not in the color dictionary.
 */
final class GeneratedDescriptionColorTest extends TestCase
{
    private EloquentPipelineStore $store;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__ . '/../../../database/migrations');
        $this->artisan('migrate')->run();
        Bus::fake();
        $this->store = new EloquentPipelineStore();
    }

    public function test_scene_colors_of_a_generated_description_do_not_reject_the_right_images(): void
    {
        $candidates = $this->discover();
        $byDomain = static fn (string $domain): array => array_values(array_filter($candidates, static fn (array $c): bool => $c['source_domain'] === $domain));

        foreach ($byDomain('acnestudios.com') as $candidate) {
            self::assertSame('verified_match', $candidate['status']);
            self::assertSame(63, $candidate['final_score']);
            self::assertSame([], $candidate['evidence']['mismatches']);
        }

        self::assertCount(3, $byDomain('acnestudios.com'));
        self::assertSame('verified_match', $byDomain('assets.levelshoes.com')[0]['status']);
        self::assertSame(53, $byDomain('assets.levelshoes.com')[0]['final_score']);
        // No code on the page: it stays out for its low score, no longer as a wrong color.
        self::assertSame('low_score_rejected', $byDomain('stoy.com')[0]['status']);
        self::assertSame('SOURCE_NOT_ALLOWED', $byDomain('stoy.com')[0]['rejection_reason']);
        self::assertSame(9, $byDomain('stoy.com')[0]['final_score']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function discover(): array
    {
        $logger = app(ProductImageEventLogger::class);
        ProductImageDiscoverySetting::query()->create(['setting_key' => 'ai_confirms_identifier_match', 'setting_value' => true, 'value_type' => 'boolean', 'is_active' => true]);
        $provider = new ScriptedSearchProvider(json_decode((string) file_get_contents(__DIR__ . '/Fixtures/acne-canada-scarf-tavily-results.json'), true, 512, JSON_THROW_ON_ERROR));
        $requestId = (new IngestProductImageDiscoveryJob([
            'client_id' => 1,
            'erp_model_id' => 'gescat-790724',
            'brand' => 'Acne Studios',
            'supplier' => 'Acne Studios',
            'model_code' => 'CA0210',
            'supplier_sku' => 'CA0210 OATMEAL MELANGE',
            'color_code' => 'OATMEAL MELANGE',
            'color_name' => 'Oatmeal Melange',
            'name' => 'Sciarpa Canada in lana',
        ]))->handle($this->store, $logger)['id'];

        (new SearchProductImageJob($requestId))->handle($this->store, $provider->manager(), $logger);
        // As in production: the first query answered, no other was sent.
        self::assertSame(['"Acne Studios" "CA0210" "OATMEAL MELANGE"'], $provider->queries);
        (new ExtractCandidateSourcesJob($requestId))->handle($this->store, $logger);

        foreach ($this->store->listCandidates($requestId) as $candidate) {
            $this->store->updateCandidate($candidate['id'], ['ai_analysis' => ['verification' => [
                'available' => true, 'status' => 'completed', 'match' => true, 'variant_safe' => true,
                'confidence' => $candidate['source_domain'] === 'stoy.com' ? 90 : 95,
                'brand_match' => true, 'model_match' => true, 'product_type_match' => true, 'color_match' => true,
            ]]]);
            (new VerifyCandidateImageJob($requestId, $candidate['id']))->handle($this->store, $logger);
        }

        return $this->store->listCandidates($requestId);
    }
}
