<?php

declare(strict_types=1);

use Padosoft\ProductImageDiscovery\Actions\ScoreCandidateImageAction;
use Padosoft\ProductImageDiscovery\DTO\CandidateImageData;
use Padosoft\ProductImageDiscovery\DTO\CandidateScoreData;
use Padosoft\ProductImageDiscovery\DTO\ProductIdentityData;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/src/Services/Support/TextNormalizer.php';
require_once dirname(__DIR__, 3) . '/src/Services/Support/DomainNormalizer.php';
require_once dirname(__DIR__, 3) . '/src/DTO/ProductIdentityData.php';
require_once dirname(__DIR__, 3) . '/src/DTO/CandidateImageData.php';
require_once dirname(__DIR__, 3) . '/src/DTO/CandidateScoreData.php';
require_once dirname(__DIR__, 3) . '/src/Actions/ScoreCandidateImageAction.php';

/**
 * Gescat request 207336 (PID request 23, Acne Studios CA0210 "Oatmeal Melange"): what a provider
 * generated to describe the image may confirm the color, never contradict it. The shop's own text
 * and the AI verdict still reject a wrong color.
 */
final class GeneratedDescriptionColorScoringTest extends TestCase
{
    private const PAGE = 'https://www.acnestudios.com/us/en/alpaca-wool-logo-scarf-oatmeal-melange/CA0405-633.html';

    private const IMAGE = 'https://www.acnestudios.com/dw/image/v2/AAXV_PRD/on/demandware.static/-/Sites-acne-product-catalog/default/dw40e6256c/images/CA/CA0210-/2000x/CA0210-633_D.jpg?sw=1120&sh=1680';

    private const SHOP_TITLE = 'Alpaca wool logo scarf - Oatmeal melange - Acne Studios';

    private const SCENE = 'A soft, oatmeal melange Acne Studios scarf with a pink woven label and delicate fringe lies gently draped against a white background.';

    private const AI_CONFIRMS = [
        'available' => true,
        'status' => 'completed',
        'confidence' => 95,
        'match' => true,
        'variant_safe' => true,
        'brand_match' => true,
        'model_match' => true,
        'product_type_match' => true,
        'color_match' => true,
    ];

    public function test_the_scene_colors_of_a_generated_description_are_not_a_color_mismatch(): void
    {
        $score = $this->score($this->candidate(self::SHOP_TITLE, self::SCENE));

        self::assertSame([], $score->evidence['mismatches']);
        self::assertSame(63, $score->finalScore);
        self::assertSame('candidate', $score->status);
        // The same image without any generated description scores the same.
        self::assertSame(63, $this->score($this->candidate(self::SHOP_TITLE, null))->finalScore);
    }

    /**
     * The price of the rule: with no other text naming a color, only the AI can still say that the
     * color is wrong.
     */
    public function test_another_color_named_only_by_the_generated_description_no_longer_rejects(): void
    {
        $score = $this->score($this->candidate(self::SHOP_TITLE, 'A black Acne Studios scarf with fringe.'));

        self::assertSame([], $score->evidence['mismatches']);
        self::assertSame(63, $score->finalScore);
        self::assertSame('candidate', $score->status);
    }

    public function test_a_generated_description_used_as_title_is_left_out_too(): void
    {
        // Tavily repeats the description as title when it has no page for the image; the stored
        // title has its whitespace collapsed, the provider metadata has not.
        $candidate = $this->candidate('A black Acne Studios scarf with fringe.', "A black Acne Studios scarf\nwith  fringe.");

        self::assertSame([], $this->score($candidate)->evidence['mismatches']);
        self::assertSame(63, $this->score($candidate)->finalScore);
    }

    public function test_another_color_in_the_shop_title_still_rejects(): void
    {
        $score = $this->score($this->candidate('Alpaca wool logo scarf - Black - Acne Studios', self::SCENE));

        self::assertSame(['color_name_mismatch'], $score->evidence['mismatches']);
        self::assertSame('WRONG_COLOR', $score->rejectionReason);
        self::assertSame(18, $score->finalScore);
    }

    public function test_another_color_in_the_page_url_still_rejects(): void
    {
        $candidate = $this->candidate(self::SHOP_TITLE, self::SCENE, page: 'https://www.acnestudios.com/us/en/alpaca-wool-logo-scarf-black/CA0405-900.html');

        self::assertSame(['color_name_mismatch'], $this->score($candidate)->evidence['mismatches']);
        self::assertSame('WRONG_COLOR', $this->score($candidate)->rejectionReason);
    }

    public function test_an_ai_color_mismatch_still_rejects(): void
    {
        $score = $this->score($this->candidate(self::SHOP_TITLE, self::SCENE, ['color_match' => false, 'variant_safe' => false] + self::AI_CONFIRMS));

        self::assertContains('ai_color_mismatch', $score->evidence['mismatches']);
        self::assertSame('WRONG_COLOR', $score->rejectionReason);
        self::assertSame(0, $score->finalScore);
    }

    public function test_a_color_named_only_by_the_generated_description_still_counts_as_a_match(): void
    {
        $score = $this->score(
            $this->candidate(self::SHOP_TITLE, 'A pink Acne Studios scarf on a white background.'),
            ['color_name' => 'Pink'],
        );

        self::assertContains('color_name', $score->evidence['matches']);
        self::assertSame([], $score->evidence['mismatches']);
        self::assertSame(78, $score->finalScore);
    }

    public function test_the_corpus_without_generated_text_keeps_what_the_shop_wrote(): void
    {
        $candidate = CandidateImageData::fromArray($this->candidate(self::SHOP_TITLE, self::SCENE));

        self::assertSame(self::SCENE, $candidate->generatedDescription());
        self::assertStringContainsString('pink woven label', $candidate->textCorpus());
        self::assertStringNotContainsString('pink', $candidate->textCorpus(withGeneratedText: false));
        self::assertStringNotContainsString('white background', $candidate->textCorpus(withGeneratedText: false));
        self::assertStringContainsString(self::SHOP_TITLE, $candidate->textCorpus(withGeneratedText: false));
        self::assertStringContainsString(self::PAGE, $candidate->textCorpus(withGeneratedText: false));
    }

    public function test_a_candidate_without_generated_text_has_the_same_corpus_either_way(): void
    {
        $candidate = CandidateImageData::fromArray($this->candidate(self::SHOP_TITLE, null) + ['description' => 'Shop snippet: white fringe.']);

        self::assertNull($candidate->generatedDescription());
        self::assertSame($candidate->textCorpus(), $candidate->textCorpus(withGeneratedText: false));
    }

    public function test_the_description_stored_by_the_quality_step_is_generated_text_too(): void
    {
        $candidate = CandidateImageData::fromArray([
            'source_page_url' => self::PAGE,
            'image_url' => self::IMAGE,
            'title' => self::SHOP_TITLE,
            'description' => self::SCENE,
            'quality_analysis' => ['image_description' => self::SCENE],
        ]);

        self::assertSame(self::SCENE, $candidate->generatedDescription());
        self::assertStringNotContainsString('pink', $candidate->textCorpus(withGeneratedText: false));
    }

    /**
     * A candidate as ExtractCandidateSourcesJob stores it: the search result's own text lives in
     * evidence.search_result, the generated description in its metadata.
     *
     * @param array<string, mixed> $ai
     * @return array<string, mixed>
     */
    private function candidate(string $title, ?string $generated, array $ai = self::AI_CONFIRMS, string $page = self::PAGE): array
    {
        return [
            'source_page_url' => $page,
            'image_url' => self::IMAGE,
            'source_domain' => 'acnestudios.com',
            'search_provider' => 'tavily',
            'title' => $title,
            'description' => $generated,
            'evidence' => ['search_result' => [
                'provider' => 'tavily',
                'title' => $title,
                'source_page_url' => $page,
                'image_url' => self::IMAGE,
                'snippet' => $generated,
                'metadata' => array_filter(['provider' => 'tavily', 'image_description' => $generated]),
            ]],
            'ai_analysis' => ['verification' => $ai],
        ];
    }

    /**
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $identity
     */
    private function score(array $candidate, array $identity = []): CandidateScoreData
    {
        $identity = ProductIdentityData::fromArray($identity + [
            'brand' => 'Acne Studios',
            'supplier' => 'Acne Studios',
            'model_code' => 'CA0210',
            'supplier_sku' => 'CA0210 OATMEAL MELANGE',
            'color_code' => 'OATMEAL MELANGE',
            'color_name' => 'Oatmeal Melange',
            'raw_payload' => ['name' => 'Sciarpa Canada in lana'],
        ]);

        return (new ScoreCandidateImageAction())->handle($identity, $candidate, [], ['ai_confirms_identifier_match' => true]);
    }
}
