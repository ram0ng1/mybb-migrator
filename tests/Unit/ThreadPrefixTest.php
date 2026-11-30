<?php

namespace Ramon\MybbMigrator\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ramon\MybbMigrator\Support\ThreadPrefix;

class ThreadPrefixTest extends TestCase
{
    public function test_name_strips_brackets_and_html(): void
    {
        $this->assertSame('WTS', ThreadPrefix::name('[WTS]'));
        $this->assertSame('WTB', ThreadPrefix::name('(WTB)'));
        $this->assertSame('For Sale', ThreadPrefix::name('<b>For&nbsp;Sale</b>'));
        $this->assertSame('Review', ThreadPrefix::name('Review'));
    }

    public function test_name_keeps_inner_brackets(): void
    {
        $this->assertSame('[A] and [B]', ThreadPrefix::name('[A] and [B]'));
    }

    public function test_name_falls_back_to_display_style(): void
    {
        $this->assertSame('Sold', ThreadPrefix::name('', '<span style="color:#000">[Sold]</span>'));
    }

    public function test_name_is_capped_at_rubric_column_length(): void
    {
        $this->assertSame(60, mb_strlen(ThreadPrefix::name(str_repeat('x', 100))));
    }

    public function test_color_reads_hex_text_color(): void
    {
        $this->assertSame('#c62828', ThreadPrefix::color('<span style="color: #C62828;">[WTS]</span>'));
        $this->assertSame('#ff0000', ThreadPrefix::color('<span style="color:#f00">x</span>'));
    }

    public function test_color_prefers_background_because_rubric_paints_the_pill(): void
    {
        $style = '<span style="background-color: #2e7d32; color: white">Review</span>';

        $this->assertSame('#2e7d32', ThreadPrefix::color($style));
    }

    public function test_color_reads_rgb_named_and_font_attribute(): void
    {
        $this->assertSame('#0a141e', ThreadPrefix::color('<span style="color: rgb(10, 20, 30)">x</span>'));
        $this->assertSame('#008000', ThreadPrefix::color('<span style="color: Green !important">x</span>'));
        $this->assertSame('#0000ff', ThreadPrefix::color('<font color="blue">x</font>'));
    }

    public function test_color_skips_near_white_and_defaults(): void
    {
        $this->assertSame('#123456', ThreadPrefix::color('<span style="background:#fff; color:#123456">x</span>'));
        $this->assertSame(ThreadPrefix::DEFAULT_COLOR, ThreadPrefix::color('<span style="color:#ffffff">x</span>'));
        $this->assertSame(ThreadPrefix::DEFAULT_COLOR, ThreadPrefix::color('[Sold]'));
        $this->assertSame(ThreadPrefix::DEFAULT_COLOR, ThreadPrefix::color('<span class="prefix-red">x</span>'));
    }

    public function test_tag_ids_keep_only_existing_tags(): void
    {
        $this->assertSame([12, 13], ThreadPrefix::tagIds('12, 13,999', [2, 12, 13]));
        $this->assertSame([], ThreadPrefix::tagIds('-1', [2, 12]));
        $this->assertSame([], ThreadPrefix::tagIds('', [2, 12]));
        $this->assertSame([2], ThreadPrefix::tagIds('2,2,0', [2]));
    }

    public function test_staff_only_when_restricted_to_staff_groups(): void
    {
        $this->assertTrue(ThreadPrefix::staffOnly('3,4,6'));
        $this->assertTrue(ThreadPrefix::staffOnly('4'));
        $this->assertFalse(ThreadPrefix::staffOnly('-1'));
        $this->assertFalse(ThreadPrefix::staffOnly(''));
        $this->assertFalse(ThreadPrefix::staffOnly('2,3,4'));
    }

    public function test_slug(): void
    {
        $this->assertSame('for-sale', ThreadPrefix::slug('For Sale'));
        $this->assertSame('prefix', ThreadPrefix::slug('★'));
    }
}
