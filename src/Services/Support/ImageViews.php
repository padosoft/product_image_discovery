<?php

declare(strict_types=1);

namespace Padosoft\ProductImageDiscovery\Services\Support;

/**
 * The views a product image can show (front, back, worn...). A request may send its own list in
 * `required_views`; without it the default list is used. The AI verifier labels each candidate
 * image with one code of the list, or with `other`.
 */
final class ImageViews
{
    public const OTHER = 'other';

    public const MAX_VIEWS = 12;

    public const MAX_QUANTITY = 10;

    public const MAX_DESCRIPTION_LENGTH = 120;

    public const CODE_PATTERN = '/\A[a-z0-9_]{1,32}\z/';

    /**
     * @var array<string, string>
     */
    private const DEFAULTS = [
        'front' => 'the product alone, seen from the front',
        'back' => 'the product alone, seen from the back',
        'side' => 'the product alone, seen from one side',
        'three_quarter' => 'the product alone, seen at an angle between front and side',
        'top' => 'the product alone, seen from above',
        'bottom' => 'the product alone, seen from below',
        'detail' => 'a close-up of one part of the product',
        'worn' => 'the product on a person or a mannequin, at any angle',
        'packaging' => 'the product with or inside its packaging',
    ];

    private const OTHER_DESCRIPTION = 'none of the other codes fits, or the image combines several views';

    /**
     * The `required_views` of a stored payload as a clean list. Jobs also run on payloads that
     * skipped the HTTP validation (console, tests), so malformed entries are dropped here.
     *
     * @return list<array{view: string, quantity: int, description: string|null}>
     */
    public static function required(mixed $requiredViews): array
    {
        $views = [];

        foreach (is_array($requiredViews) ? $requiredViews : [] as $entry) {
            $code = is_array($entry) ? ($entry['view'] ?? null) : null;

            if (! is_string($code) || $code === self::OTHER || isset($views[$code]) || preg_match(self::CODE_PATTERN, $code) !== 1) {
                continue;
            }

            $description = TextNormalizer::nullableString($entry['description'] ?? null);
            $views[$code] = [
                'view' => $code,
                'quantity' => max(0, min(self::MAX_QUANTITY, (int) ($entry['quantity'] ?? 0))),
                'description' => $description === null ? null : mb_substr($description, 0, self::MAX_DESCRIPTION_LENGTH),
            ];

            if (count($views) === self::MAX_VIEWS) {
                break;
            }
        }

        return array_values($views);
    }

    /**
     * Code => what the code means, `other` last: the request's own views, or the default list.
     *
     * @param list<array{view: string, quantity: int, description: string|null}> $requiredViews
     * @return array<string, string>
     */
    public static function vocabulary(array $requiredViews = []): array
    {
        $vocabulary = [];

        foreach ($requiredViews as $view) {
            $vocabulary[$view['view']] = $view['description'] ?? self::DEFAULTS[$view['view']] ?? str_replace('_', ' ', $view['view']);
        }

        return ($vocabulary === [] ? self::DEFAULTS : $vocabulary) + [self::OTHER => self::OTHER_DESCRIPTION];
    }

    /**
     * The label to store for what the AI answered: a code of the vocabulary, or `other`.
     *
     * @param array<string, string> $vocabulary
     */
    public static function label(mixed $answer, array $vocabulary): string
    {
        $answer = is_string($answer) ? strtolower(trim($answer)) : '';

        return isset($vocabulary[$answer]) ? $answer : self::OTHER;
    }
}
