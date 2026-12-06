<?php

namespace Ramon\MybbMigrator\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ramon\MybbMigrator\Support\ViewCount;

/**
 * Regra do mybb:discussion-views para o novo view_count.
 */
class ViewCountTest extends TestCase
{
    /** Padrão: soma as views do MyBB às que o Flarum já contou. */
    public function test_adds_to_current_count_by_default(): void
    {
        $this->assertSame(1516, ViewCount::merge(1500, 16, false));
    }

    /** --replace: o valor do MyBB substitui o atual. */
    public function test_replace_overwrites_current_count(): void
    {
        $this->assertSame(1500, ViewCount::merge(1500, 16, true));
    }

    /** Valores negativos (dado corrompido) nunca deixam a contagem abaixo de zero. */
    public function test_never_negative(): void
    {
        $this->assertSame(0, ViewCount::merge(-5, 0, true));
        $this->assertSame(3, ViewCount::merge(-5, 3, false));
    }
}
