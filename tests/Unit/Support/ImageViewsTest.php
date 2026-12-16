<?php

declare(strict_types=1);

namespace Padosoft\ProductImageDiscovery\Tests\Unit\Support;

use Padosoft\ProductImageDiscovery\Services\Support\ImageViews;
use PHPUnit\Framework\TestCase;

final class ImageViewsTest extends TestCase
{
    public function test_without_required_views_the_vocabulary_is_the_default_list_plus_other(): void
    {
        self::assertSame(
            ['front', 'back', 'side', 'three_quarter', 'top', 'bottom', 'detail', 'worn', 'packaging', 'other'],
            array_keys(ImageViews::vocabulary()),
        );
        self::assertSame(ImageViews::vocabulary(), ImageViews::vocabulary(ImageViews::required(null)));
        self::assertSame(ImageViews::vocabulary(), ImageViews::vocabulary(ImageViews::required([])));
    }

    public function test_the_views_of_the_request_replace_the_default_list(): void
    {
        $views = ImageViews::required([
            ['view' => 'front', 'quantity' => 1],
            ['view' => 'sole', 'quantity' => 0, 'description' => '  the sole   of the shoe '],
            ['view' => 'worn', 'quantity' => 2, 'description' => 'on a skier'],
            ['view' => 'ski_tip', 'quantity' => 1],
        ]);

        self::assertSame([
            ['view' => 'front', 'quantity' => 1, 'description' => null],
            ['view' => 'sole', 'quantity' => 0, 'description' => 'the sole of the shoe'],
            ['view' => 'worn', 'quantity' => 2, 'description' => 'on a skier'],
            ['view' => 'ski_tip', 'quantity' => 1, 'description' => null],
        ], $views);

        $vocabulary = ImageViews::vocabulary($views);

        // A view with a quantity of 0 stays a code: the image of a covered view must not fall into `other`.
        self::assertSame(['front', 'sole', 'worn', 'ski_tip', 'other'], array_keys($vocabulary));
        self::assertSame('the product alone, seen from the front', $vocabulary['front']);
        self::assertSame('the sole of the shoe', $vocabulary['sole']);
        self::assertSame('on a skier', $vocabulary['worn']);
        self::assertSame('ski tip', $vocabulary['ski_tip']);
    }

    public function test_malformed_entries_of_a_stored_payload_are_dropped(): void
    {
        $views = ImageViews::required([
            'not an entry',
            ['quantity' => 1],
            ['view' => 'Front', 'quantity' => 1],
            ['view' => 'two words', 'quantity' => 1],
            ['view' => "back\n", 'quantity' => 1],
            ['view' => 'other', 'quantity' => 1],
            ['view' => str_repeat('a', 33), 'quantity' => 1],
            ['view' => 'back', 'quantity' => 99, 'description' => str_repeat('x', 200)],
            ['view' => 'back', 'quantity' => 1],
            ['view' => 'side', 'quantity' => -3, 'description' => ['not', 'a', 'string']],
            ['view' => '360', 'quantity' => '2'],
        ]);

        self::assertSame(['back', 'side', '360'], array_column($views, 'view'));
        self::assertSame([10, 0, 2], array_column($views, 'quantity'));
        self::assertSame(120, mb_strlen($views[0]['description']));
        self::assertNull($views[1]['description']);
    }

    public function test_no_more_than_twelve_views_are_kept(): void
    {
        $views = ImageViews::required(array_map(
            static fn (int $number): array => ['view' => 'view_' . $number, 'quantity' => 1],
            range(1, 20),
        ));

        self::assertCount(12, $views);
        self::assertSame('view_12', $views[11]['view']);
    }

    public function test_an_answer_outside_the_vocabulary_is_labelled_other(): void
    {
        $vocabulary = ImageViews::vocabulary();

        self::assertSame('back', ImageViews::label('back', $vocabulary));
        self::assertSame('back', ImageViews::label(' Back ', $vocabulary));
        self::assertSame('other', ImageViews::label('other', $vocabulary));
        self::assertSame('other', ImageViews::label('rear', $vocabulary));
        self::assertSame('other', ImageViews::label(null, $vocabulary));
        self::assertSame('other', ImageViews::label(['back'], $vocabulary));
        self::assertSame('360', ImageViews::label('360', ImageViews::vocabulary(ImageViews::required([['view' => '360', 'quantity' => 1]]))));
    }
}
