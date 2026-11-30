<?php

namespace Ramon\MybbMigrator\Gui;

/**
 * Fonte única da verdade dos passos expostos no painel de admin.
 *
 * Cada passo mapeia para um comando `mybb:*` JÁ EXISTENTE — o painel apenas o
 * orquestra (via {@see \Ramon\MybbMigrator\Console\GuiRunCommand}), então a
 * migração roda exatamente igual à execução por CLI. A ordem e as dependências
 * seguem o README §4.
 *
 * Estrutura de cada item:
 *  - key:        nome curto (sem "mybb:"), usado como chave de status e na URL
 *  - command:    nome completo do comando Symfony
 *  - phase:      '0' | '1' | '2' | '3' | 'media' | 'diag'
 *  - force:      passa --force ao executar (todos menos test-bio-render)
 *  - dangerous:  pede confirmação no painel (wipe / revert-* destrutivos)
 *  - options:    opções extras suportadas pelo comando, expostas na UI
 *                (dry-run, limit, username, ...) — ver addOption() de cada um
 *  - fixedArgs:  flags SEMPRE passados ao comando (além de --force), sem UI —
 *                reusa um comando num modo específico (ex.: users --passwords-only)
 */
class StepCatalog
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            // ---- Fase 0: preparação (destrutiva) ----
            self::s('wipe', 'mybb:wipe', '0', dangerous: true),

            // ---- Fase 1: núcleo (a ordem importa) ----
            self::s('groups',      'mybb:groups',      '1'),
            self::s('users',       'mybb:users',       '1', options: ['dry-run', 'limit']),
            self::s('avatars',     'mybb:avatars',     '1', options: ['skip-file-check']),
            self::s('tags',        'mybb:tags',        '1'),
            self::s('content',     'mybb:content',     '1', options: ['limit', 'skip-soft-deleted']),
            self::s('likes',       'mybb:likes',       '1', options: ['recover-likers']),
            self::s('permissions', 'mybb:permissions', '1'),
            self::s('forum-perms', 'mybb:forum-perms', '1'),

            // ---- Fase 2: conteúdo secundário ----
            self::s('subscriptions',  'mybb:subscriptions',  '2'),
            self::s('messages',       'mybb:messages',       '2', options: ['dry-run', 'limit', 'keep-missing-users', 'no-subject-header']),
            // Limpeza das discussões privadas que a versão antiga de
            // mybb:messages criou no fof/byobu. Manual: é destrutiva e só faz
            // sentido depois de conferir as conversas no flarum/messages.
            self::s('messages-drop-byobu', 'mybb:messages-drop-byobu', '2', dangerous: true, options: ['dry-run', 'include-native'], manual: true),
            self::s('polls',          'mybb:polls',          '2', options: ['dry-run']),
            self::s('prefixes',       'mybb:prefixes',       '2', options: ['dry-run', 'overwrite']),
            self::s('trade-feedback', 'mybb:trade-feedback', '2'),
            // --photo-owner fica de fora do painel: o valor "1" (id do admin) chegaria
            // como flag booleana (GuiRunCommand trata '1' como true).
            self::s('reviews',        'mybb:reviews',        '2', options: ['dry-run', 'photos', 'photo-base-url']),
            // Recalcula ranking/notas/contagens de todos os produtos (ex.: depois
            // de mudar "Reviews before a product is ranked" no admin).
            self::s('reviews-refresh', 'mybb:reviews-refresh', '2', options: ['dry-run'], manual: true),
            self::s('make-admin',     'mybb:make-admin',     '2', options: ['username', 'like'], requiresUsername: true, manual: true),

            // ---- Mídia: imagens remotas e anexos (fora das sequências) ----
            // Ficam de fora de "Rodar tudo" DE PROPÓSITO: baixam arquivos da
            // internet e consomem disco, então são sempre uma decisão explícita,
            // com limite, depois de conferir o resultado numa amostra.
            self::s('images',      'mybb:images',      'media', options: ['dry-run', 'discussion', 'limit', 'max-mb', 'max-file-mb', 'hosts', 'all-hosts', 'posts', 'retry-failed', 'relink-only', 'no-optimize', 'no-webp', 'quality', 'max-dim', 'min-gain', 'host-delay', 'retries'], manual: true),
            self::s('attachments', 'mybb:attachments', 'media', options: ['dry-run', 'limit', 'max-mb', 'max-file-mb', 'uploads-dir', 'include-hidden', 'retry-failed', 'no-optimize', 'no-webp', 'quality', 'max-dim', 'min-gain', 'host-delay', 'retries'], manual: true),
            // Reencoda o que JÁ está no disco (quem migrou antes da otimização
            // existir, ou rodou com --no-optimize). Troca o arquivo, a linha do
            // fof/upload e a URL dentro dos posts, nessa ordem.
            // Fotos de reviews que ficaram como link (imgur) → disco da extensão.
            // Manual: baixa arquivos; rodar depois de mybb:reviews.
            self::s('reviews-localize-photos', 'mybb:reviews-localize-photos', 'media', options: ['dry-run', 'limit', 'host-delay', 'insecure'], manual: true),
            self::s('optimize-media', 'mybb:optimize-media', 'media', options: ['dry-run', 'limit', 'kind', 'quality', 'max-dim', 'min-gain', 'no-webp', 'keep-old', 'include-orphans', 'include-avatars', 'skip-map'], manual: true),

            // O mesmo comando com `--all`: mapa + arquivos sem linha no mapa +
            // avatares, sem limite. É o "trate TODAS as imagens" — inclusive as
            // que já passaram por aqui, que simplesmente não rendem ganho e são
            // devolvidas intactas.
            self::s('optimize-media-all', 'mybb:optimize-media', 'media', fixedArgs: ['all'], options: ['dry-run', 'limit', 'quality', 'max-dim', 'min-gain', 'no-webp', 'keep-old'], manual: true),

            // ---- Fase 3: limpeza / fidelidade (rodar só o que precisar) ----
            self::s('fix-charset',          'mybb:fix-charset',          '3'),
            self::s('fix-smilies',          'mybb:fix-smilies',          '3'),
            self::s('fix-emojis',           'mybb:fix-emojis',           '3'),
            self::s('fix-tapatalk-emoji',   'mybb:fix-tapatalk-emoji',   '3'),
            self::s('normalize-bbcode',     'mybb:normalize-bbcode',     '3'),
            self::s('fix-size-bbcode',      'mybb:fix-size-bbcode',      '3'),
            self::s('fix-font-bbcode',      'mybb:fix-font-bbcode',      '3'),
            self::s('strip-orphan-bbcode',  'mybb:strip-orphan-bbcode',  '3'),
            self::s('rebuild-formatting',   'mybb:rebuild-formatting',   '3', options: ['dry-run']),
            self::s('fix-spacing',          'mybb:fix-spacing',          '3', options: ['dry-run']),
            self::s('fix-pseudo-lists',     'mybb:fix-pseudo-lists',     '3', options: ['dry-run']),
            self::s('revert-md-strike-sub', 'mybb:revert-md-strike-sub', '3', dangerous: true),
            self::s('revert-ispoiler',      'mybb:revert-ispoiler',      '3', dangerous: true),
            self::s('fix-quotes',           'mybb:fix-quotes',           '3'),
            self::s('restore-quotes',       'mybb:restore-quotes',       '3'),
            self::s('compact-quotes',       'mybb:compact-quotes',       '3'),
            self::s('restore-quote-mentions', 'mybb:restore-quote-mentions', '3'),
            self::s('revert-quote-mentions',  'mybb:revert-quote-mentions',  '3', dangerous: true),
            self::s('fix-user-mentions',    'mybb:fix-user-mentions',    '3'),
            self::s('fix-mention-slugs',    'mybb:fix-mention-slugs',    '3'),
            self::s('fix-signatures',       'mybb:fix-signatures',       '3'),
            self::s('reimport-signatures',  'mybb:reimport-signatures',  '3'),
            self::s('migrate-signatures',   'mybb:migrate-signatures',   '3'),
            self::s('fix-usernames',        'mybb:fix-usernames',        '3', options: ['dry-run']),
            self::s('apply-nicknames',      'mybb:apply-nicknames',      '3', options: ['dry-run']),
            self::s('fix-discussion-slugs', 'mybb:fix-discussion-slugs', '3', options: ['dry-run']),
            self::s('fix-pm-parse',         'mybb:fix-pm-parse',         '3'),
            self::s('recover-protected',    'mybb:recover-protected',    '3'),

            // ---- Diagnóstico ----
            // Levar só as senhas legadas para um Flarum já populado (ex.: produção
            // migrada por dump do banco, sem a tabela mybb_legacy_passwords). Roda
            // `mybb:users --passwords-only`: preenche a companheira para quem já
            // existe e não tem linha, sem tocar em users/grupos.
            self::s('legacy-passwords', 'mybb:users', 'diag', fixedArgs: ['passwords-only'], options: ['dry-run']),
            self::s('test-credentials', 'mybb:test-credentials', 'diag', options: ['username']),
        ];
    }

    /**
     * @return array<string, array<string, mixed>> indexado por key
     */
    public static function indexed(): array
    {
        $out = [];
        foreach (self::all() as $step) {
            $out[$step['key']] = $step;
        }

        return $out;
    }

    public static function find(string $key): ?array
    {
        return self::indexed()[$key] ?? null;
    }

    /**
     * Sequências guiadas (chaves em ordem). `all` = fase 1 + 2. Passos marcados
     * como `manual` (ex.: make-admin, que exige um --username específico) ficam
     * de fora — assim como wipe (fase 0) e os passos de limpeza (fase 3). Eles
     * continuam visíveis para execução individual no painel.
     *
     * @return array<int, string>
     */
    public static function sequence(string $name): array
    {
        $keys = static function (string $phase): array {
            return array_values(array_map(
                static fn ($s) => $s['key'],
                array_filter(
                    self::all(),
                    static fn ($s) => $s['phase'] === $phase && empty($s['manual'])
                )
            ));
        };

        return match ($name) {
            'phase1' => $keys('1'),
            'phase2' => $keys('2'),
            'all'    => array_merge($keys('1'), $keys('2')),
            default  => [],
        };
    }

    /**
     * @param array<int, string> $options
     */
    private static function s(
        string $key,
        string $command,
        string $phase,
        bool $force = true,
        bool $dangerous = false,
        array $options = [],
        bool $requiresUsername = false,
        bool $manual = false,
        array $fixedArgs = [],
    ): array {
        return [
            'key'              => $key,
            'command'          => $command,
            'phase'            => $phase,
            'force'            => $force,
            'dangerous'        => $dangerous,
            'options'          => $options,
            'requiresUsername' => $requiresUsername,
            'manual'           => $manual,
            'fixedArgs'        => $fixedArgs,
        ];
    }
}
