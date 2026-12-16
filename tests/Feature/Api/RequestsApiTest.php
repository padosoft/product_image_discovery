<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Fixtures\FakeIngestJob;
use Tests\Feature\Api\Fixtures\FakeProductImageDiscoveryCandidate;
use Tests\Feature\Api\Fixtures\FakeProductImageDiscoveryRequest;

final class RequestsApiTest extends ApiTestCase
{
    public function test_ingest_requires_authentication(): void
    {
        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload())
            ->assertUnauthorized();
    }

    public function test_ingest_requires_write_ability(): void
    {
        $this->authenticate(['read']);

        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload())
            ->assertForbidden();
    }

    public function test_ingest_validates_required_fields(): void
    {
        $this->authenticate(['write']);

        $this->postJson('/api/product-image-discovery/requests', [
            'client_id' => 10,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['erp_model_id', 'erp_model_color_id']);
    }

    public function test_ingest_upserts_and_dispatches_the_configured_job(): void
    {
        Bus::fake();
        $this->authenticate(['write']);

        $response = $this->postJson('/api/product-image-discovery/requests', $this->requestPayload());

        $response->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'queued');

        $record = FakeProductImageDiscoveryRequest::query()->firstOrFail();
        $this->assertSame('queued', $record->status);
        $this->assertSame('Pado', $record->brand);

        Bus::assertDispatched(FakeIngestJob::class, function (FakeIngestJob $job) use ($record): bool {
            return (string) $job->requestId === (string) $record->getKey();
        });

        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload([
            'brand' => 'Updated Brand',
        ]))->assertOk();

        $this->assertSame(1, FakeProductImageDiscoveryRequest::query()->count());
        $this->assertSame('Updated Brand', FakeProductImageDiscoveryRequest::query()->firstOrFail()->brand);
    }

    public function test_ingest_accepts_barcode_alias_and_persists_it_as_ean(): void
    {
        Bus::fake();
        $this->authenticate(['write']);

        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload([
            'ean' => null,
            'barcode' => '80 50000 000012',
        ]))->assertCreated();

        $record = FakeProductImageDiscoveryRequest::query()->firstOrFail();

        $this->assertSame('8050000000012', $record->ean);
        $this->assertSame('80 50000 000012', $record->raw_payload['barcode'] ?? null);
    }

    public function test_ingest_stores_the_required_views(): void
    {
        Bus::fake();
        $this->authenticate(['write']);

        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload([
            'required_views' => [
                ['view' => 'front', 'quantity' => 1],
                ['view' => 'back', 'quantity' => 0, 'description' => 'the back of the jacket', 'unknown' => 'dropped'],
            ],
        ]))->assertCreated();

        $rawPayload = FakeProductImageDiscoveryRequest::query()->firstOrFail()->raw_payload;

        $this->assertSame([
            ['view' => 'front', 'quantity' => 1, 'description' => null],
            ['view' => 'back', 'quantity' => 0, 'description' => 'the back of the jacket'],
        ], $rawPayload['required_views']);
        $this->assertSame('Pado', $rawPayload['brand']);
    }

    public function test_ingest_never_stores_a_view_code_with_surrounding_whitespace(): void
    {
        Bus::fake();
        $this->authenticate(['write']);

        // The framework trims request strings before validation; where it does not, the pattern refuses the code.
        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload([
            'required_views' => [['view' => "side\n", 'quantity' => 1]],
        ]))->assertCreated();

        $this->assertSame(
            [['view' => 'side', 'quantity' => 1, 'description' => null]],
            FakeProductImageDiscoveryRequest::query()->firstOrFail()->raw_payload['required_views'],
        );
    }

    public function test_ingest_keeps_the_required_views_next_to_a_raw_payload_of_the_client(): void
    {
        Bus::fake();
        $this->authenticate(['write']);

        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload([
            'raw_payload' => ['erp' => 'row 12', 'required_views' => [['view' => 'never validated']]],
            'required_views' => [['view' => 'worn', 'quantity' => 2]],
        ]))->assertCreated();

        $this->assertSame([
            'erp' => 'row 12',
            'required_views' => [['view' => 'worn', 'quantity' => 2, 'description' => null]],
        ], FakeProductImageDiscoveryRequest::query()->firstOrFail()->raw_payload);
    }

    public function test_ingest_without_required_views_stores_the_payload_as_before(): void
    {
        Bus::fake();
        $this->authenticate(['write']);

        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload())->assertCreated();
        $this->assertSame($this->requestPayload(), FakeProductImageDiscoveryRequest::query()->firstOrFail()->raw_payload);

        // An empty list, a null, and a list sent only inside raw_payload all mean "no views".
        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload(['required_views' => []]))->assertOk();
        $this->assertArrayNotHasKey('required_views', FakeProductImageDiscoveryRequest::query()->firstOrFail()->raw_payload);

        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload(['required_views' => null]))->assertOk();
        $this->assertArrayNotHasKey('required_views', FakeProductImageDiscoveryRequest::query()->firstOrFail()->raw_payload);

        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload([
            'raw_payload' => ['erp' => 'row 12', 'required_views' => [['view' => 'front', 'quantity' => 1]]],
        ]))->assertOk();
        $this->assertSame(['erp' => 'row 12'], FakeProductImageDiscoveryRequest::query()->firstOrFail()->raw_payload);
    }

    #[DataProvider('malformedRequiredViews')]
    public function test_ingest_rejects_malformed_required_views(mixed $requiredViews, string $invalidField): void
    {
        Bus::fake();
        $this->authenticate(['write']);

        $this->postJson('/api/product-image-discovery/requests', $this->requestPayload(['required_views' => $requiredViews]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$invalidField]);

        $this->assertSame(0, FakeProductImageDiscoveryRequest::query()->count());
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function malformedRequiredViews(): array
    {
        $view = static fn (array $overrides = []): array => $overrides + ['view' => 'front', 'quantity' => 1];

        return [
            'not a list' => ['front', 'required_views'],
            'a map instead of a list' => [['front' => 1], 'required_views'],
            'more than twelve views' => [array_map(static fn (int $n): array => ['view' => 'view_' . $n, 'quantity' => 1], range(1, 13)), 'required_views'],
            'an entry that is not an object' => [['front'], 'required_views.0'],
            'no view' => [[['quantity' => 1]], 'required_views.0.view'],
            'an uppercase code' => [[$view(['view' => 'Front'])], 'required_views.0.view'],
            'a code with a space' => [[$view(['view' => 'front view'])], 'required_views.0.view'],
            'a code longer than 32 characters' => [[$view(['view' => str_repeat('a', 33)])], 'required_views.0.view'],
            'the reserved code' => [[$view(['view' => 'other'])], 'required_views.0.view'],
            'the same code twice' => [[$view(), $view()], 'required_views.1.view'],
            'no quantity' => [[['view' => 'front']], 'required_views.0.quantity'],
            'a negative quantity' => [[$view(['quantity' => -1])], 'required_views.0.quantity'],
            'a quantity above ten' => [[$view(['quantity' => 11])], 'required_views.0.quantity'],
            'a quantity that is not a number' => [[$view(['quantity' => 'two'])], 'required_views.0.quantity'],
            'a description longer than 120 characters' => [[$view(['description' => str_repeat('x', 121)])], 'required_views.0.description'],
            'a description that is not text' => [[$view(['description' => ['front']])], 'required_views.0.description'],
        ];
    }

    public function test_search_and_show_return_expected_data_with_read_ability(): void
    {
        $this->authenticate(['read']);

        $record = FakeProductImageDiscoveryRequest::query()->create([
            'client_id' => 10,
            'erp_model_id' => 'MODEL-001',
            'erp_model_color_id' => 'MODEL-001-BLK',
            'status' => 'manual_review',
            'brand' => 'Pado',
            'supplier' => 'Supplier X',
            'raw_payload' => ['foo' => 'bar'],
            'selected_candidate_id' => null,
        ]);

        $candidate = FakeProductImageDiscoveryCandidate::query()->create([
            'request_id' => $record->getKey(),
            'client_id' => 10,
            'source_domain' => 'supplier.example',
            'source_page_url' => 'https://supplier.example/p/model-001',
            'image_url' => 'https://supplier.example/images/model-001.jpg',
            'status' => 'candidate',
            'final_score' => 78,
        ]);

        $record->forceFill(['best_candidate_id' => $candidate->getKey()])->save();

        $this->getJson('/api/product-image-discovery/requests/search?client_id=10&manual_review_required=1&source_domain=supplier.example')
            ->assertOk()
            ->assertJsonPath('data.0.id', $record->getKey())
            ->assertJsonPath('data.0.status', 'manual_review');

        $record->forceFill(['ean' => '8050000000012'])->save();

        $this->getJson('/api/product-image-discovery/requests/search?barcode=8050000000012')
            ->assertOk()
            ->assertJsonPath('data.0.id', $record->getKey());

        $this->getJson('/api/product-image-discovery/requests/' . $record->getKey())
            ->assertOk()
            ->assertJsonPath('data.id', $record->getKey())
            ->assertJsonPath('data.best_candidate.id', $candidate->getKey());
    }

    public function test_show_requires_read_ability(): void
    {
        $record = FakeProductImageDiscoveryRequest::query()->create([
            'client_id' => 10,
            'erp_model_id' => 'MODEL-001',
            'erp_model_color_id' => 'MODEL-001-BLK',
            'status' => 'queued',
            'raw_payload' => ['foo' => 'bar'],
        ]);

        $this->authenticate(['write']);

        $this->getJson('/api/product-image-discovery/requests/' . $record->getKey())
            ->assertForbidden();
    }

    public function test_retry_clears_completed_pipeline_phases_and_redispatches_ingest(): void
    {
        Bus::fake();

        $record = FakeProductImageDiscoveryRequest::query()->create([
            'client_id' => 10,
            'erp_model_id' => 'MODEL-001',
            'erp_model_color_id' => 'MODEL-001-BLK',
            'status' => 'no_candidates_found',
            'attempts' => 1,
            'raw_payload' => [
                'name' => 'Sample Sneaker',
                'context' => [
                    'ingest' => ['payload_hash' => 'abc'],
                    'search' => ['completed_at' => '2026-10-08T08:00:00+00:00'],
                    'extract' => ['completed_at' => '2026-10-08T08:01:00+00:00'],
                    'debug' => ['kept' => true],
                ],
            ],
        ]);

        $this->authenticate(['write']);

        $this->postJson('/api/product-image-discovery/requests/' . $record->getKey() . '/retry')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $record->refresh();

        $this->assertSame('queued', $record->status);
        $this->assertSame(2, $record->attempts);
        $this->assertSame('Sample Sneaker', $record->raw_payload['name']);
        $this->assertSame(['debug' => ['kept' => true]], $record->raw_payload['context']);

        Bus::assertDispatched(FakeIngestJob::class, function (FakeIngestJob $job) use ($record): bool {
            return (string) $job->requestId === (string) $record->getKey();
        });
    }
}
