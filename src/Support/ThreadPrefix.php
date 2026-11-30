<?php

namespace Ramon\MybbMigrator\Support;

use Illuminate\Support\Str;

/**
 * Traduz uma linha de `{prefix}threadprefixes` do MyBB para os campos de um
 * prefixo da extensão Rubric (ernestdefoe/rubric).
 *
 * No MyBB o prefixo tem:
 *  - `prefix`: o texto (às vezes com colchetes: "[WTS]");
 *  - `displaystyle`: HTML livre, normalmente `<span style="color:#c00">[WTS]</span>`;
 *  - `forums`: "-1" (todos) ou lista de fid separados por vírgula;
 *  - `groups`: "-1" (todos) ou lista de gid que podem usar o prefixo.
 *
 * Funções puras para poderem ser testadas sem banco.
 */
final class ThreadPrefix
{
    /** Cor usada quando o displaystyle não traz nenhuma. */
    public const DEFAULT_COLOR = '#6b7280';

    /** Grupos de equipe do MyBB: administradores, super moderadores e moderadores. */
    private const STAFF_GROUPS = [3, 4, 6];

    /** Texto do prefixo, sem HTML e sem os colchetes em volta ("[WTS]" vira "WTS"). */
    public static function name(string $prefix, string $displayStyle = ''): string
    {
        $text = self::plain($prefix);

        if ($text === '') {
            $text = self::plain($displayStyle);
        }

        // Só tira o par de colchetes/parênteses que envolve o texto inteiro.
        if (preg_match('/^[\[(]\s*([^\[\]()]+?)\s*[\])]$/u', $text, $m)) {
            $text = $m[1];
        }

        return mb_substr(trim($text), 0, 60);
    }

    /**
     * Cor do prefixo para o Rubric, normalizada para `#rrggbb`. O Rubric usa a
     * cor como FUNDO da etiqueta (o texto ganha contraste sozinho), então o
     * fundo do displaystyle vem primeiro e a cor do texto é o plano B. Cores
     * quase brancas são ignoradas: viravam uma etiqueta invisível. Sem cor
     * reconhecível, a padrão.
     */
    public static function color(string $displayStyle): string
    {
        $html = html_entity_decode($displayStyle, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $patterns = [
            '/background(?:-color)?\s*:\s*([^;"\'>]+)/i',
            '/(?<![-\w])color\s*:\s*([^;"\'>]+)/i',
            '/\bcolor\s*=\s*["\']?([^"\'\s>]+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (! preg_match_all($pattern, $html, $matches)) {
                continue;
            }

            foreach ($matches[1] as $value) {
                $hex = self::toHex(trim($value));

                if ($hex !== null && ! self::nearWhite($hex)) {
                    return $hex;
                }
            }
        }

        return self::DEFAULT_COLOR;
    }

    private static function nearWhite(string $hex): bool
    {
        [$r, $g, $b] = array_map('hexdec', str_split(substr($hex, 1), 2));

        return (0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255 > 0.92;
    }

    /**
     * Tags (fid = id da tag) onde o prefixo vale. Lista vazia = todas, que é
     * como o Rubric representa "sem restrição".
     *
     * @param int[] $existingTagIds tags que existem no Flarum (fóruns-link não viram tag)
     * @return int[]
     */
    public static function tagIds(string $forums, array $existingTagIds): array
    {
        $ids = self::idList($forums);

        if ($ids === null) {
            return [];
        }

        $existing = array_flip(array_map('intval', $existingTagIds));

        return array_values(array_filter($ids, fn (int $id) => isset($existing[$id])));
    }

    /** Prefixo que só a equipe (admins/mods) podia usar no MyBB. */
    public static function staffOnly(string $groups): bool
    {
        $ids = self::idList($groups);

        if ($ids === null || $ids === []) {
            return false;
        }

        return array_diff($ids, self::STAFF_GROUPS) === [];
    }

    public static function slug(string $name): string
    {
        return mb_substr(Str::slug($name) ?: 'prefix', 0, 70);
    }

    /**
     * "-1", "" ou "all" = sem restrição (null); senão a lista de ids positivos.
     *
     * @return int[]|null
     */
    private static function idList(string $value): ?array
    {
        $value = trim($value);

        if ($value === '' || $value === '-1' || strtolower($value) === 'all') {
            return null;
        }

        $ids = [];

        foreach (explode(',', $value) as $part) {
            $id = (int) trim($part);

            if ($id === -1) {
                return null;
            }

            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    private static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', Charset::fix($text)));
    }

    private static function toHex(string $css): ?string
    {
        $css = strtolower(trim($css, " \t\n\r\0\x0B!"));
        $css = trim(str_replace('important', '', $css), ' !');

        if (preg_match('/^#([0-9a-f]{6})$/', $css, $m)) {
            return '#' . $m[1];
        }

        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $css, $m)) {
            return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }

        if (preg_match('/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})/', $css, $m)) {
            return sprintf('#%02x%02x%02x', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
        }

        return self::NAMED[$css] ?? null;
    }

    /** As cores nomeadas que aparecem em prefixos de fórum. */
    private const NAMED = [
        'black' => '#000000', 'white' => '#ffffff', 'red' => '#ff0000', 'darkred' => '#8b0000',
        'green' => '#008000', 'darkgreen' => '#006400', 'lime' => '#00ff00', 'blue' => '#0000ff',
        'darkblue' => '#00008b', 'navy' => '#000080', 'orange' => '#ffa500', 'darkorange' => '#ff8c00',
        'purple' => '#800080', 'gray' => '#808080', 'grey' => '#808080', 'silver' => '#c0c0c0',
        'maroon' => '#800000', 'olive' => '#808000', 'teal' => '#008080', 'aqua' => '#00ffff',
        'fuchsia' => '#ff00ff', 'yellow' => '#ffff00', 'gold' => '#ffd700', 'brown' => '#a52a2a',
    ];
}
