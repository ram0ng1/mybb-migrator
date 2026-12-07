<?php

namespace Ramon\MybbMigrator\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ramon\MybbMigrator\Support\UserNote;

/**
 * Regras do mybb:user-notes para o texto do bloco de notas.
 */
class UserNoteTest extends TestCase
{
    /** Quebras de linha do Windows/Mac antigo viram "\n" e o espaço do fim sai. */
    public function test_normalizes_line_breaks_and_trailing_space(): void
    {
        $this->assertSame("linha 1\nlinha 2\nlinha 3", UserNote::clean("linha 1\r\nlinha 2\rlinha 3  \r\n\r\n"));
    }

    /** Caracteres de controle somem; tab fica. */
    public function test_strips_control_characters_but_keeps_tabs(): void
    {
        $this->assertSame("a\tb", UserNote::clean("a\tb\x00\x07"));
    }

    /** O mojibake do fórum (UTF-8 lido como Latin-1) é reparado, como no resto do migrador. */
    public function test_repairs_double_encoded_text(): void
    {
        $this->assertSame('Navalha ótima', UserNote::clean('Navalha Ã³tima'));
    }

    /** Texto puro: marcação fica como foi escrita. */
    public function test_keeps_text_as_written(): void
    {
        $this->assertSame('<b>x</b> [b]y[/b]', UserNote::clean('<b>x</b> [b]y[/b]'));
    }

    public function test_null_becomes_empty(): void
    {
        $this->assertSame('', UserNote::clean(null));
    }
}
