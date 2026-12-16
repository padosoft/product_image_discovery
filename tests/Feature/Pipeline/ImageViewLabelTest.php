<?php

declare(strict_types=1);

namespace Tests\Feature\Pipeline;

use Illuminate\Support\Facades\Bus;
use Padosoft\ProductImageDiscovery\Ai\Agents\ProductImageCandidateVerifierAgent;
use Padosoft\ProductImageDiscovery\Jobs\ExtractCandidateSourcesJob;
use Padosoft\ProductImageDiscovery\Jobs\IngestProductImageDiscoveryJob;
use Padosoft\ProductImageDiscovery\Jobs\SearchProductImageJob;
use Padosoft\ProductImageDiscovery\Jobs\VerifyCandidateImageJob;
use Padosoft\ProductImageDiscovery\Models\ProductImageDiscoveryRequest;
use Padosoft\ProductImageDiscovery\Services\Ai\ProductImageAiVerifier;
use Padosoft\ProductImageDiscovery\Services\Logging\ProductImageEventLogger;
use Padosoft\ProductImageDiscovery\Services\Storage\EloquentPipelineStore;
use Padosoft\ProductImageDiscovery\Services\Support\ImageViews;
use Padosoft\ProductImageDiscovery\Tests\Support\ScriptedSearchProvider;
use Padosoft\ProductImageDiscovery\Tests\TestCase;

/**
 * The AI verification also labels the view each candidate image shows. The label is read from the
 * image, so it exists only when the image is attached to the call, and it never changes a score.
 */
final class ImageViewLabelTest extends TestCase
{
    private const REQUIRED_VIEWS = [
        ['view' => 'front', 'quantity' => 1],
        ['view' => 'back', 'quantity' => 0, 'description' => 'the back of the jacket'],
        ['view' => 'worn', 'quantity' => 1],
    ];

    private const BODY = [
        'client_id' => 1,
        'erp_model_id' => 'JACKET',
        'brand' => 'Herno',
        'model_code' => 'HJ-2041',
        'color_name' => 'Camel',
    ];

    private EloquentPipelineStore $store;

    private ProductImageEventLogger $logger;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('product-image-discovery.ai.enabled', true);
        $app['config']->set('product-image-discovery.ai.provider', 'regolo');
        $app['config']->set('product-image-discovery.ai.providers.regolo.api_key', 'fake-key');
        $app['config']->set('product-image-discovery.ai.fail_silently', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__ . '/../../../database/migrations');
        $this->artisan('migrate')->run();
        Bus::fake();
        $this->store = new EloquentPipelineStore();
        $this->logger = app(ProductImageEventLogger::class);
    }

    public function test_each_verified_candidate_gets_a_view_of_the_request(): void
    {
        config()->set('product-image-discovery.ai.attach_remote_image', true);
        // The third answer is not one of the request's codes.
        $this->fakeAgent(['view' => 'back', 'view_confidence' => 91], ['view' => 'worn', 'view_confidence' => 64], ['view' => 'side', 'view_confidence' => 80]);

        $candidates = $this->discover('JACKET-1', self::REQUIRED_VIEWS);

        self::assertSame([
            ['view' => 'front', 'quantity' => 1, 'description' => null],
            ['view' => 'back', 'quantity' => 0, 'description' => 'the back of the jacket'],
            ['view' => 'worn', 'quantity' => 1, 'description' => null],
        ], $this->store->getRequest($candidates[0]['request_id'])['context']['search']['required_views']);

        self::assertSame(
            [['back', 91, true], ['worn', 64, true], ['other', 0, true]],
            array_map(static fn (array $candidate): array => [
                $candidate['ai_analysis']['verification']['view'],
                $candidate['ai_analysis']['verification']['view_confidence'],
                $candidate['ai_analysis']['verification']['image_attached'],
            ], $candidates),
        );

        ProductImageCandidateVerifierAgent::assertPrompted(
            static fn (object $prompt): bool => str_contains($prompt->prompt, 'the back of the jacket')
                && ! str_contains($prompt->prompt, 'three_quarter')
                && ! str_contains($prompt->prompt, 'required_views'),
        );
    }

    public function test_without_required_views_the_default_codes_are_used(): void
    {
        config()->set('product-image-discovery.ai.attach_remote_image', true);
        $this->fakeAgent(['view' => 'three_quarter', 'view_confidence' => 77], ['view' => 'packaging', 'view_confidence' => 55], ['view' => 'other', 'view_confidence' => 40]);

        $candidates = $this->discover('JACKET-1', null);

        self::assertSame([], $this->store->getRequest($candidates[0]['request_id'])['context']['search']['required_views']);
        self::assertSame(
            ['three_quarter', 'packaging', 'other'],
            array_map(static fn (array $candidate): string => $candidate['ai_analysis']['verification']['view'], $candidates),
        );
    }

    public function test_the_label_changes_no_score_and_is_absent_without_the_attached_image(): void
    {
        config()->set('product-image-discovery.ai.attach_remote_image', true);
        $this->fakeAgent(['view' => 'back', 'view_confidence' => 91], ['view' => 'worn', 'view_confidence' => 64], ['view' => 'front', 'view_confidence' => 80]);
        $labelled = $this->discover('JACKET-1', self::REQUIRED_VIEWS);

        config()->set('product-image-discovery.ai.attach_remote_image', false);
        $this->fakeAgent([], [], []);
        $plain = $this->discover('JACKET-2', self::REQUIRED_VIEWS);

        $outcome = static fn (array $candidate): array => [$candidate['status'], $candidate['final_score'], $candidate['visual_match_score'], $candidate['rejection_reason']];

        self::assertSame(array_map($outcome, $plain), array_map($outcome, $labelled));
        self::assertGreaterThan(0, $labelled[0]['final_score']);

        foreach ($plain as $candidate) {
            self::assertFalse($candidate['ai_analysis']['verification']['image_attached']);
            self::assertArrayNotHasKey('view', $candidate['ai_analysis']['verification']);
            self::assertArrayNotHasKey('view_confidence', $candidate['ai_analysis']['verification']);
        }

        // The echo says what the request asked, with or without the image.
        self::assertCount(3, $this->store->getRequest($plain[0]['request_id'])['context']['search']['required_views']);
    }

    public function test_a_request_stored_by_the_api_and_ingested_by_id_keeps_its_views(): void
    {
        config()->set('product-image-discovery.ai.attach_remote_image', true);
        $this->fakeAgent(['view' => 'worn', 'view_confidence' => 83], ['view' => 'front', 'view_confidence' => 72], ['view' => 'detail', 'view_confidence' => 60]);

        // The production path: POST /requests saves the body in raw_payload, then ingest runs by id.
        $body = self::BODY + ['erp_model_color_id' => 'JACKET-API', 'required_views' => ImageViews::required(self::REQUIRED_VIEWS)];
        $requestId = ProductImageDiscoveryRequest::query()->create($body + ['raw_payload' => $body, 'status' => 'queued'])->getKey();
        (new IngestProductImageDiscoveryJob($requestId))->handle($this->store, $this->logger);

        $candidates = $this->searchAndVerify($requestId);

        self::assertSame(ImageViews::required(self::REQUIRED_VIEWS), $this->store->getRequest($requestId)['context']['search']['required_views']);
        // `detail` is a default code, not one of this request's.
        self::assertSame(
            [['worn', 83], ['front', 72], ['other', 0]],
            array_map(static fn (array $candidate): array => [
                $candidate['ai_analysis']['verification']['view'],
                $candidate['ai_analysis']['verification']['view_confidence'],
            ], $candidates),
        );
    }

    /**
     * @param list<array<string, mixed>>|null $requiredViews
     * @return list<array<string, mixed>>
     */
    private function discover(string $erpModelColorId, ?array $requiredViews): array
    {
        return $this->searchAndVerify((new IngestProductImageDiscoveryJob(array_filter(self::BODY + [
            'erp_model_color_id' => $erpModelColorId,
            'required_views' => $requiredViews,
        ])))->handle($this->store, $this->logger)['id']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchAndVerify(int|string $requestId): array
    {
        $provider = new ScriptedSearchProvider(['"HJ-2041"' => array_map(static fn (string $shot): array => [
            'title' => 'Herno HJ-2041 padded jacket Camel',
            'page_url' => 'https://www.shop.example/herno-hj-2041-padded-jacket-camel.html',
            'image_url' => "https://cdn.shop.example/images/HJ-2041-camel-{$shot}.jpg",
            'source_domain' => 'shop.example',
        ], ['a', 'b', 'c'])]);

        (new SearchProductImageJob($requestId))->handle($this->store, $provider->manager(), $this->logger);
        (new ExtractCandidateSourcesJob($requestId))->handle($this->store, $this->logger);

        foreach ($this->store->listCandidates($requestId) as $candidate) {
            (new VerifyCandidateImageJob($requestId, $candidate['id']))->handle($this->store, $this->logger, aiVerifier: new ProductImageAiVerifier());
        }

        return array_values($this->store->listCandidates($requestId));
    }

    /**
     * One answer per candidate, in the order they are verified.
     *
     * @param array<string, mixed> ...$views
     */
    private function fakeAgent(array ...$views): void
    {
        ProductImageCandidateVerifierAgent::fake(array_map(static fn (array $view): array => [
            'match' => true,
            'variant_safe' => true,
            'confidence' => 92,
            'brand_match' => true,
            'model_match' => true,
            'color_match' => true,
            'product_type_match' => true,
            'image_quality_ok' => true,
            'rejection_reason' => '',
            'notes' => 'Camel padded jacket.',
        ] + $view, $views))->preventStrayPrompts();
    }
}
