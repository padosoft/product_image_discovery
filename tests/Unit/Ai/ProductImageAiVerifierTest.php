<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Padosoft\ProductImageDiscovery\Ai\Agents\ProductImageCandidateVerifierAgent;
use Padosoft\ProductImageDiscovery\Services\Ai\ProductImageAiVerifier;
use Padosoft\ProductImageDiscovery\Tests\TestCase;

final class ProductImageAiVerifierTest extends TestCase
{
    private const IDENTITY = ['brand' => 'Nike', 'model_code' => 'Air Force 1 07', 'color_name' => 'White'];

    private const CANDIDATE = [
        'title' => "Nike Air Force 1 '07 Men's Shoes White",
        'source_page_url' => 'https://www.nike.com/t/air-force-1-07-mens-shoes-jBrhbr',
        'image_url' => 'https://static.nike.com/a/images/t_prod/w_1200/air-force-1-07.jpg',
    ];

    public function test_it_uses_laravel_ai_sdk_agent_and_returns_structured_verification(): void
    {
        ProductImageCandidateVerifierAgent::fake([[
            'match' => true,
            'variant_safe' => true,
            'confidence' => 91,
            'brand_match' => true,
            'model_match' => true,
            'color_match' => true,
            'product_type_match' => true,
            'image_quality_ok' => true,
            'rejection_reason' => '',
            'notes' => 'Candidate looks consistent with the product-color identity.',
        ]])->preventStrayPrompts();

        config()->set('product-image-discovery.ai.enabled', true);
        config()->set('product-image-discovery.ai.provider', 'regolo');
        config()->set('product-image-discovery.ai.providers.regolo.api_key', 'fake-key');
        config()->set('product-image-discovery.ai.fail_silently', false);

        $result = (new ProductImageAiVerifier())->verify([
            'brand' => 'Nike',
            'model_code' => 'Air Force 1 07',
            'color_name' => 'White',
        ], [
            'title' => "Nike Air Force 1 '07 Men's Shoes White",
            'source_page_url' => 'https://www.nike.com/t/air-force-1-07-mens-shoes-jBrhbr',
            'image_url' => 'https://static.nike.com/a/images/t_prod/w_1200/air-force-1-07.jpg',
            'width' => 1200,
            'height' => 1200,
        ]);

        self::assertTrue($result->available);
        self::assertTrue($result->match);
        self::assertTrue($result->variantSafe);
        self::assertSame(91, $result->confidence);
        self::assertSame('regolo', $result->provider);

        ProductImageCandidateVerifierAgent::assertPrompted(
            static fn (object $prompt): bool => str_contains($prompt->prompt, 'Air Force 1 07')
                && str_contains($prompt->prompt, 'candidate_image')
                && str_contains($prompt->prompt, 'wrong_product_is_worse_than_no_image')
                && str_contains($prompt->prompt, 'inspect_attached_image_before_metadata')
                && str_contains($prompt->prompt, 'accept_visible_color_synonyms'),
        );
    }

    public function test_it_skips_when_ai_is_disabled(): void
    {
        config()->set('product-image-discovery.ai.enabled', false);

        $result = (new ProductImageAiVerifier())->verify([], []);

        self::assertFalse($result->enabled);
        self::assertSame('skipped', $result->status);
    }

    public function test_it_labels_the_view_of_the_attached_image_with_the_default_codes(): void
    {
        $this->fakeAgent(['view' => 'back', 'view_confidence' => 88], attachImage: true);

        $result = (new ProductImageAiVerifier())->verify(self::IDENTITY, self::CANDIDATE);

        self::assertTrue($result->imageAttached);
        self::assertSame('back', $result->view);
        self::assertSame(88, $result->viewConfidence);
        self::assertSame(['image_attached' => true, 'view' => 'back', 'view_confidence' => 88], array_slice($result->toArray(), -3, 3, true));

        ProductImageCandidateVerifierAgent::assertPrompted(
            static fn (object $prompt): bool => $prompt->attachments->count() === 1
                && $prompt->attachments->first()->url === self::CANDIDATE['image_url']
                && str_contains($prompt->prompt, '"image_view"')
                && str_contains($prompt->prompt, '"three_quarter"')
                && str_contains($prompt->prompt, '"other"')
                && str_contains((string) $prompt->agent->instructions(), 'view_confidence'),
        );
    }

    public function test_the_views_of_the_request_are_the_codes_and_their_quantities_stay_out_of_the_prompt(): void
    {
        $this->fakeAgent(['view' => 'sole', 'view_confidence' => 70], attachImage: true);
        $views = [
            ['view' => 'front', 'quantity' => 0],
            ['view' => 'sole', 'quantity' => 2, 'description' => 'the sole of the shoe'],
        ];

        $result = (new ProductImageAiVerifier())->verify(
            self::IDENTITY + ['raw_payload' => ['name' => 'Air Force', 'required_views' => $views, 'context' => ['search' => ['required_views' => $views]]]],
            self::CANDIDATE,
            $views,
        );

        self::assertSame('sole', $result->view);

        ProductImageCandidateVerifierAgent::assertPrompted(
            static fn (object $prompt): bool => str_contains($prompt->prompt, 'the sole of the shoe')
                && str_contains($prompt->prompt, '"front"')
                && ! str_contains($prompt->prompt, 'three_quarter')
                && ! str_contains($prompt->prompt, 'required_views')
                && ! str_contains($prompt->prompt, 'quantity'),
        );
    }

    public function test_an_answer_outside_the_codes_becomes_other_with_no_confidence(): void
    {
        $this->fakeAgent(['view' => 'rear', 'view_confidence' => 93], attachImage: true);

        $result = (new ProductImageAiVerifier())->verify(self::IDENTITY, self::CANDIDATE);

        self::assertSame('other', $result->view);
        self::assertSame(0, $result->viewConfidence);
        // The verdict is read as before.
        self::assertTrue($result->match);
        self::assertSame(91, $result->confidence);
    }

    public function test_without_the_attached_image_no_view_is_asked_or_kept(): void
    {
        // The model answers a view although none was asked: it is not kept.
        $this->fakeAgent(['view' => 'front', 'view_confidence' => 99], attachImage: false);

        $result = (new ProductImageAiVerifier())->verify(self::IDENTITY, self::CANDIDATE, [['view' => 'front', 'quantity' => 1]]);

        self::assertFalse($result->imageAttached);
        self::assertNull($result->view);
        self::assertFalse($result->toArray()['image_attached']);
        self::assertArrayNotHasKey('view', $result->toArray());
        self::assertArrayNotHasKey('view_confidence', $result->toArray());
        self::assertSame(91, $result->confidence);

        ProductImageCandidateVerifierAgent::assertPrompted(
            static fn (object $prompt): bool => $prompt->attachments->isEmpty()
                && ! str_contains($prompt->prompt, 'image_view')
                && ! str_contains((string) $prompt->agent->instructions(), 'view_confidence'),
        );
    }

    public function test_a_candidate_without_an_image_url_is_not_labelled_even_with_the_attachment_on(): void
    {
        $this->fakeAgent(['view' => 'front', 'view_confidence' => 99], attachImage: true);

        $result = (new ProductImageAiVerifier())->verify(self::IDENTITY, ['title' => 'Nike Air Force 1 White', 'source_page_url' => self::CANDIDATE['source_page_url']]);

        self::assertFalse($result->imageAttached);
        self::assertNull($result->view);
    }

    public function test_a_failed_call_says_whether_the_image_was_attached(): void
    {
        ProductImageCandidateVerifierAgent::fake(static fn () => throw new \RuntimeException('The provider could not fetch the image.'));
        $this->configureAi(attachImage: true);
        config()->set('product-image-discovery.ai.fail_silently', true);

        $result = (new ProductImageAiVerifier())->verify(self::IDENTITY, self::CANDIDATE);

        self::assertSame('failed', $result->status);
        self::assertTrue($result->toArray()['image_attached']);
        self::assertArrayNotHasKey('view', $result->toArray());
    }

    /**
     * @param array<string, mixed> $view
     */
    private function fakeAgent(array $view, bool $attachImage): void
    {
        ProductImageCandidateVerifierAgent::fake([[
            'match' => true,
            'variant_safe' => true,
            'confidence' => 91,
            'brand_match' => true,
            'model_match' => true,
            'color_match' => true,
            'product_type_match' => true,
            'image_quality_ok' => true,
            'rejection_reason' => '',
            'notes' => 'White low-top sneaker.',
        ] + $view])->preventStrayPrompts();

        $this->configureAi($attachImage);
    }

    private function configureAi(bool $attachImage): void
    {
        config()->set('product-image-discovery.ai.enabled', true);
        config()->set('product-image-discovery.ai.provider', 'regolo');
        config()->set('product-image-discovery.ai.providers.regolo.api_key', 'fake-key');
        config()->set('product-image-discovery.ai.fail_silently', false);
        config()->set('product-image-discovery.ai.attach_remote_image', $attachImage);
    }
}
