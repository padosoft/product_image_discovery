<?php

declare(strict_types=1);

namespace Padosoft\ProductImageDiscovery\Actions;

use Padosoft\ProductImageDiscovery\DTO\CandidateImageData;
use Padosoft\ProductImageDiscovery\DTO\CandidateScoreData;
use Padosoft\ProductImageDiscovery\DTO\ProductIdentityData;
use Padosoft\ProductImageDiscovery\Services\Support\DomainNormalizer;
use Padosoft\ProductImageDiscovery\Services\Support\TextNormalizer;

final class ScoreCandidateImageAction
{
    /**
     * @param CandidateImageData|array<string, mixed> $candidate
     * @param array<string, mixed> $trustedSource
     * @param array<string, mixed> $settings
     */
    public function handle(ProductIdentityData $identity, CandidateImageData|array $candidate, array $trustedSource = [], array $settings = []): CandidateScoreData
    {
        $candidate = is_array($candidate) ? CandidateImageData::fromArray($candidate) : $candidate;

        $source = $this->resolveSource($candidate, $trustedSource);
        $corpus = $candidate->textCorpus();
        $structured = $candidate->structuredData;
        $evidence = ['matches' => [], 'mismatches' => [], 'source' => $source];
        $issues = [];
        $riskPenalty = 0;

        $tolerateAdjacentColors = $this->enabled($settings, 'tolerate_adjacent_colors');

        [$textualScore, $textEvidence, $strongMatches, $flags] = $this->scoreTextual($identity, $candidate, $corpus, $tolerateAdjacentColors);
        [$structuredScore, $structuredEvidence, $structuredStrongMatches, $structuredFlags] = $this->scoreStructured($identity, $structured, $tolerateAdjacentColors);
        [$aiEvidence, $aiFlags] = $this->scoreAiVerification($candidate->aiAnalysis, $settings);

        $strongMatches = array_merge($strongMatches, $structuredStrongMatches);
        $flags = array_merge($flags, array_filter($structuredFlags), array_filter($aiFlags));
        $evidence['matches'] = array_merge($textEvidence['matches'], $structuredEvidence['matches'], $aiEvidence['matches']);
        $evidence['mismatches'] = array_merge($textEvidence['mismatches'], $structuredEvidence['mismatches'], $aiEvidence['mismatches']);

        $brandMatched = (bool) ($flags['brand_matched'] ?? false);
        $brandMismatch = (bool) ($flags['brand_mismatch'] ?? false);
        $colorMatched = (bool) ($flags['color_matched'] ?? false);
        $colorMismatch = (bool) ($flags['color_mismatch'] ?? false);
        $modelMatched = (bool) ($flags['model_matched'] ?? false);
        $modelMismatch = (bool) ($flags['model_mismatch'] ?? false);

        if ($brandMismatch) {
            $riskPenalty += (int) ($settings['brand_mismatch_penalty'] ?? 40);
            $issues[] = 'WRONG_BRAND';
        }

        if ($colorMismatch) {
            $riskPenalty += (int) ($settings['color_mismatch_penalty'] ?? 45);
            $issues[] = 'WRONG_COLOR';
        }

        if ($modelMismatch) {
            $riskPenalty += (int) ($settings['model_mismatch_penalty'] ?? 50);
            $issues[] = 'WRONG_PRODUCT';
        }

        $sourceScore = $source['trusted'] ? (int) round(((int) $source['trust_score']) * 0.20) : 0;

        if (! $source['trusted']) {
            $riskPenalty += (int) ($settings['non_trusted_source_penalty'] ?? 15);
            $issues[] = 'SOURCE_NOT_ALLOWED';
        }

        if (! $source['allow_download']) {
            $riskPenalty += 20;
            $issues[] = 'DOWNLOAD_NOT_ALLOWED';
        }

        if ($candidate->robotsAllowed === false) {
            $riskPenalty += 30;
            $issues[] = 'ROBOTS_OR_PERMISSION_BLOCKED';
        }

        // The AI verdict weighs 15 points; with the ai_confirms_identifier_match setting a full
        // confirmation of a candidate whose code (or EAN) is already on the page weighs 35, as
        // much as the code: the two together reach the candidate threshold from an untrusted
        // shop, while a lookalike without the code still cannot.
        [$visualCap, $visualWeight] = [15, 0.15];

        if ($this->enabled($settings, 'ai_confirms_identifier_match')
            && $strongMatches !== []
            && $aiEvidence['mismatches'] === []
            && in_array('ai_visual_verification', $aiEvidence['matches'], true)) {
            [$visualCap, $visualWeight] = [35, 0.35];
            $evidence['matches'][] = 'ai_confirms_identifier_match';
        }

        $visualScore = min($visualCap, (int) round($this->visualRawScore($candidate) * $visualWeight));
        $qualityScore = max(0, min(100, $candidate->qualityScore));
        $qualityContribution = (int) round($qualityScore * 0.10);
        $qualityPassed = $qualityScore >= (int) ($settings['min_quality_score'] ?? 70);

        if ($qualityScore > 0 && ! $qualityPassed) {
            $issues[] = 'LOW_QUALITY';
        }

        $finalScore = max(0, min(100, $sourceScore + $textualScore + $structuredScore + $visualScore + $qualityContribution - $riskPenalty));
        $hasStrongMatch = count($strongMatches) > 0;
        $status = $finalScore >= (int) ($settings['min_candidate_score'] ?? 45) && ! $modelMismatch && ! $colorMismatch && ! $brandMismatch
            ? 'candidate'
            : 'low_score_rejected';
        $rejectionReason = $status === 'low_score_rejected'
            ? ($issues[0] ?? 'LOW_CONFIDENCE')
            : null;

        $evidence['strong_matches'] = array_values(array_unique($strongMatches));
        $evidence['component_scores'] = [
            'source' => $sourceScore,
            'textual' => $textualScore,
            'structured' => $structuredScore,
            'visual' => $visualScore,
            'quality' => $qualityContribution,
            'risk_penalty' => $riskPenalty,
        ];

        return new CandidateScoreData(
            sourceTrustScore: $sourceScore,
            textualMatchScore: $textualScore,
            structuredMatchScore: $structuredScore,
            visualMatchScore: $visualScore,
            qualityScore: $qualityScore,
            riskPenalty: $riskPenalty,
            finalScore: $finalScore,
            evidence: $evidence,
            issues: array_values(array_unique($issues)),
            hasStrongMatch: $hasStrongMatch,
            sourceTrusted: $source['trusted'],
            allowAutoPublish: $source['allow_auto_publish'],
            allowDownload: $source['allow_download'],
            brandMatched: $brandMatched,
            brandMismatch: $brandMismatch,
            colorMatched: $colorMatched,
            colorMismatch: $colorMismatch,
            modelMatched: $modelMatched,
            modelMismatch: $modelMismatch,
            qualityPassed: $qualityPassed,
            robotsAllowed: $candidate->robotsAllowed,
            rejectionReason: $rejectionReason,
            status: $status,
        );
    }

    /**
     * @return array{0:int,1:array{matches:list<string>,mismatches:list<string>},2:list<string>,3:array<string, bool>}
     */
    private function scoreTextual(ProductIdentityData $identity, CandidateImageData $candidate, string $corpus, bool $tolerateAdjacentColors): array
    {
        $score = 0;
        $matches = [];
        $mismatches = [];
        $strongMatches = [];
        $flags = [];

        if ($identity->brand !== null) {
            if (TextNormalizer::containsWord($corpus, $identity->brand)) {
                $score += 10;
                $matches[] = 'brand';
                $flags['brand_matched'] = true;
            }
        }

        if ($identity->ean !== null && str_contains(preg_replace('/\D+/', '', $corpus) ?? '', $identity->ean)) {
            $score += 40;
            $matches[] = 'ean';
            $strongMatches[] = 'ean';
            $flags['model_matched'] = true;
        }

        if (TextNormalizer::containsExactCode($corpus, $identity->supplierSku)
            || TextNormalizer::containsCodePrefix($corpus, $identity->supplierSku)) {
            $score += 35;
            $matches[] = 'supplier_sku';
            $strongMatches[] = 'supplier_sku';
        }

        if (TextNormalizer::containsExactCode($corpus, $identity->sku)) {
            $score += 25;
            $matches[] = 'sku';
            $strongMatches[] = 'sku';
        }

        if (TextNormalizer::containsExactCode($corpus, $identity->modelCode)
            || TextNormalizer::containsCodePrefix($corpus, $identity->modelCode)) {
            $score += 35;
            $matches[] = 'model_code';
            $strongMatches[] = 'model_code';
            $flags['model_matched'] = true;
        } elseif (TextNormalizer::containsPhrase($corpus, $identity->modelCode)) {
            $score += 25;
            $matches[] = 'model_phrase';
            $strongMatches[] = 'model_phrase';
            $flags['model_matched'] = true;
        } elseif (TextNormalizer::hasSimilarCodeMismatch($corpus, $identity->modelCode)) {
            $mismatches[] = 'model_code_similar_mismatch';
            $flags['model_mismatch'] = true;
        }

        if ($identity->colorCode !== null && TextNormalizer::containsExactCode($corpus, $identity->colorCode)) {
            $score += 12;
            $matches[] = 'color_code';
            $flags['color_matched'] = true;
        }

        // Retailers spell color variants as "<code>-<color code>": the same model code followed by
        // another color code is a different variant, never this product.
        $attachedColorCodes = [];

        foreach (array_unique(array_filter([$identity->supplierSku, $identity->modelCode])) as $code) {
            $attachedColorCodes = array_merge($attachedColorCodes, TextNormalizer::colorCodesAfterCode($corpus, $code, $identity->colorCode));
        }

        $expectedColorCode = TextNormalizer::normalizeCode($identity->colorCode);
        $attachesExpectedColor = in_array($expectedColorCode, $attachedColorCodes, true);
        $attachesOtherColors = array_diff($attachedColorCodes, [$expectedColorCode]) !== [];

        // A page listing several variants (expected one included) proves neither: leave it neutral.
        if ($attachesExpectedColor && ! $attachesOtherColors && ! in_array('color_code', $matches, true)) {
            $score += 12;
            $matches[] = 'color_code';
            $flags['color_matched'] = true;
        } elseif ($attachesOtherColors && ! $attachesExpectedColor) {
            $mismatches[] = 'color_code_variant_mismatch';
            $flags['color_mismatch'] = true;
        }

        $expectedColor = TextNormalizer::canonicalColor($identity->colorName, $tolerateAdjacentColors);

        if ($expectedColor !== null) {
            $mentionedColors = TextNormalizer::mentionedColors($corpus, $tolerateAdjacentColors);
            // A generated image description names the colors of the whole scene ("pink label",
            // "white background"): it may confirm the color as before, never contradict it.
            $ownColors = TextNormalizer::mentionedColors($candidate->textCorpus(withGeneratedText: false), $tolerateAdjacentColors);

            if (in_array($expectedColor, $mentionedColors, true)) {
                $score += 15;
                $matches[] = 'color_name';
                $flags['color_matched'] = true;
            } elseif ($tolerateAdjacentColors && TextNormalizer::colorsAreAdjacent($expectedColor, $ownColors)) {
                // Neither a match nor a mismatch: no points, no penalty.
                $matches[] = 'color_name_adjacent';
            } elseif ($ownColors !== []) {
                $mismatches[] = 'color_name_mismatch';
                $flags['color_mismatch'] = true;
            }
        }

        foreach (['season' => $identity->season, 'material' => $identity->material, 'category' => $identity->category] as $field => $value) {
            if ($value !== null && TextNormalizer::containsWord($corpus, $value)) {
                $score += 3;
                $matches[] = $field;
            }
        }

        if ($candidate->role === 'main_product_image') {
            $score += 5;
            $matches[] = 'main_product_image_role';
        }

        return [min(100, $score), ['matches' => $matches, 'mismatches' => $mismatches], $strongMatches, $flags];
    }

    /**
     * @param array<string, mixed> $structured
     * @return array{0:int,1:array{matches:list<string>,mismatches:list<string>},2:list<string>,3:array<string, bool>}
     */
    private function scoreStructured(ProductIdentityData $identity, array $structured, bool $tolerateAdjacentColors): array
    {
        $score = 0;
        $matches = [];
        $mismatches = [];
        $strongMatches = [];
        $flags = [];

        $brand = $this->structuredValue($structured, ['brand', 'manufacturer']);

        if ($identity->brand !== null && $brand !== null) {
            if (TextNormalizer::normalizeText($brand) === $identity->normalizedBrand()) {
                $score += 12;
                $matches[] = 'structured_brand';
                $flags['brand_matched'] = true;
            } else {
                $mismatches[] = 'structured_brand_mismatch';
                $flags['brand_mismatch'] = true;
            }
        }

        $gtin = TextNormalizer::normalizeEan($this->structuredValue($structured, ['gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14', 'ean']));

        if ($identity->ean !== null && $gtin !== null) {
            if ($identity->ean === $gtin) {
                $score += 45;
                $matches[] = 'structured_gtin';
                $strongMatches[] = 'ean';
                $flags['model_matched'] = true;
            } else {
                $mismatches[] = 'structured_gtin_mismatch';
                $flags['model_mismatch'] = true;
            }
        }

        foreach (['supplier_sku' => $identity->supplierSku, 'sku' => $identity->sku, 'mpn' => $identity->modelCode] as $field => $expected) {
            $actual = $this->structuredValue($structured, [$field, str_replace('_', '', $field)]);

            if ($expected === null || $actual === null) {
                continue;
            }

            if (TextNormalizer::normalizeCode($actual) === TextNormalizer::normalizeCode($expected)) {
                $score += $field === 'mpn' ? 35 : 30;
                $matches[] = 'structured_' . $field;
                $strongMatches[] = $field === 'mpn' ? 'model_code' : $field;

                if ($field === 'mpn') {
                    $flags['model_matched'] = true;
                }
            } elseif ($field === 'mpn') {
                $mismatches[] = 'structured_model_code_mismatch';
                $flags['model_mismatch'] = true;
            }
        }

        $expectedColor = TextNormalizer::canonicalColor($identity->colorName, $tolerateAdjacentColors);
        $actualColorValue = $this->structuredValue($structured, ['color', 'colour']);
        $actualColor = TextNormalizer::canonicalColor($actualColorValue, $tolerateAdjacentColors);

        if ($expectedColor !== null && $actualColor !== null) {
            $actualColors = TextNormalizer::mentionedColors((string) $actualColorValue, $tolerateAdjacentColors);

            if ($expectedColor === $actualColor || in_array($expectedColor, $actualColors, true)) {
                $score += 15;
                $matches[] = 'structured_color';
                $flags['color_matched'] = true;
            } elseif ($tolerateAdjacentColors && TextNormalizer::colorsAreAdjacent($expectedColor, $actualColors)) {
                $matches[] = 'structured_color_adjacent';
            } else {
                $mismatches[] = 'structured_color_mismatch';
                $flags['color_mismatch'] = true;
            }
        }

        return [min(100, $score), ['matches' => $matches, 'mismatches' => $mismatches], $strongMatches, $flags];
    }

    /**
     * Opt-in scoring rules are off unless the setting is a true value (true, 1, "true", "on").
     *
     * @param array<string, mixed> $settings
     */
    private function enabled(array $settings, string $key): bool
    {
        $value = $settings[$key] ?? false;

        return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param list<string> $keys
     */
    private function structuredValue(array $structured, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $structured)) {
                continue;
            }

            $value = $structured[$key];

            if (is_array($value) && isset($value['name'])) {
                return TextNormalizer::nullableString($value['name']);
            }

            if (is_scalar($value)) {
                return TextNormalizer::nullableString($value);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $trustedSource
     * @return array{trusted:bool,trust_score:int,allow_auto_publish:bool,allow_download:bool}
     */
    private function resolveSource(CandidateImageData $candidate, array $trustedSource): array
    {
        $candidateDomain = DomainNormalizer::normalizeDomain($candidate->sourceDomain ?? $candidate->sourcePageUrl);
        $trustedDomain = DomainNormalizer::normalizeDomain($trustedSource['domain'] ?? null);
        $sourceActive = ($trustedSource['is_active'] ?? true) !== false;
        $domainMatches = $trustedDomain !== null && $candidateDomain !== null && ($candidateDomain === $trustedDomain || str_ends_with($candidateDomain, '.' . $trustedDomain));
        $trusted = $candidate->sourceTrusted || ($sourceActive && $domainMatches);
        $trustScore = $trusted ? (int) ($trustedSource['trust_score'] ?? $candidate->sourceTrustScore) : $candidate->sourceTrustScore;

        return [
            'trusted' => $trusted,
            'trust_score' => max(0, min(100, $trustScore)),
            'allow_auto_publish' => $trusted && (bool) ($trustedSource['allow_auto_publish'] ?? $candidate->allowAutoPublish),
            'allow_download' => $trusted ? (bool) ($trustedSource['allow_download'] ?? $candidate->allowDownload) : $candidate->allowDownload,
        ];
    }

    private function visualRawScore(CandidateImageData $candidate): int
    {
        if ($candidate->visualMatchScore > 0) {
            return $candidate->visualMatchScore;
        }

        $verification = is_array($candidate->aiAnalysis['verification'] ?? null)
            ? $candidate->aiAnalysis['verification']
            : null;

        if ($verification !== null
            && ($verification['available'] ?? false) === true
            && ($verification['status'] ?? null) === 'completed'
            && isset($verification['confidence'])
            && is_numeric($verification['confidence'])) {
            if (($verification['match'] ?? false) !== true || ($verification['variant_safe'] ?? false) !== true) {
                return 0;
            }

            return max(0, min(100, (int) $verification['confidence']));
        }

        foreach (['match_score', 'score', 'confidence', 'vision_score'] as $key) {
            if (! isset($candidate->aiAnalysis[$key]) || ! is_numeric($candidate->aiAnalysis[$key])) {
                continue;
            }

            $value = (float) $candidate->aiAnalysis[$key];

            return (int) round($value <= 1 ? $value * 100 : $value);
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $aiAnalysis
     * @param array<string, mixed> $settings
     * @return array{0:array{matches:list<string>,mismatches:list<string>},1:array<string, bool>}
     */
    private function scoreAiVerification(array $aiAnalysis, array $settings): array
    {
        $verification = is_array($aiAnalysis['verification'] ?? null) ? $aiAnalysis['verification'] : null;

        if ($verification === null
            || ($verification['available'] ?? false) !== true
            || ($verification['status'] ?? null) !== 'completed') {
            return [['matches' => [], 'mismatches' => []], []];
        }

        $confidence = max(0, min(100, (int) ($verification['confidence'] ?? 0)));
        $threshold = max(0, min(100, (int) ($settings['ai_mismatch_confidence_threshold'] ?? 70)));
        $matches = [];
        $mismatches = [];
        $flags = [];

        if ($confidence < $threshold) {
            return [['matches' => [], 'mismatches' => []], []];
        }

        if (($verification['brand_match'] ?? false) === true) {
            $matches[] = 'ai_brand';
            $flags['brand_matched'] = true;
        } else {
            $mismatches[] = 'ai_brand_mismatch';
        }

        if (($verification['model_match'] ?? false) === true) {
            $matches[] = 'ai_model';
            $flags['model_matched'] = true;
        } else {
            $mismatches[] = 'ai_model_mismatch';
            $flags['model_mismatch'] = true;
        }

        if (($verification['product_type_match'] ?? false) === true) {
            $matches[] = 'ai_product_type';
        } else {
            $mismatches[] = 'ai_product_type_mismatch';
            $flags['model_mismatch'] = true;
        }

        if (($verification['color_match'] ?? false) === true) {
            $matches[] = 'ai_color';
            $flags['color_matched'] = true;
        } else {
            $mismatches[] = 'ai_color_mismatch';
            $flags['color_mismatch'] = true;
        }

        if (($verification['variant_safe'] ?? false) === true && ($verification['match'] ?? false) === true) {
            $matches[] = 'ai_visual_verification';
        } else {
            $mismatches[] = 'ai_variant_unsafe';
            $flags['color_mismatch'] = true;
        }

        return [
            [
                'matches' => array_values(array_unique($matches)),
                'mismatches' => array_values(array_unique($mismatches)),
            ],
            $flags,
        ];
    }
}
