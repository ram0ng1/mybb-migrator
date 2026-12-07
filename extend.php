<?php

namespace Ramon\MybbMigrator;

use Flarum\Extend;
use Ramon\MybbMigrator\Api\Controller\CancelController;
use Ramon\MybbMigrator\Api\Controller\ComparePostController;
use Ramon\MybbMigrator\Api\Controller\DetectMediaController;
use Ramon\MybbMigrator\Api\Controller\LogController;
use Ramon\MybbMigrator\Api\Controller\RunStepController;
use Ramon\MybbMigrator\Api\Controller\SaveConnectionController;
use Ramon\MybbMigrator\Api\Controller\StatusController;
use Ramon\MybbMigrator\Api\Controller\TestConnectionController;
use Ramon\MybbMigrator\Auth\MybbPasswordChecker;
use Ramon\MybbMigrator\Console\FixCharsetCommand;
use Ramon\MybbMigrator\Console\FixControlCharsCommand;
use Ramon\MybbMigrator\Console\GuiRunCommand;
use Ramon\MybbMigrator\Console\LocalizeReviewPhotosCommand;
use Ramon\MybbMigrator\Console\RefreshReviewsCommand;
use Ramon\MybbMigrator\Console\FixDiscussionSlugsCommand;
use Ramon\MybbMigrator\Console\FixEmojisCommand;
use Ramon\MybbMigrator\Console\FixFontBbcodeCommand;
use Ramon\MybbMigrator\Console\FixMentionSlugsCommand;
use Ramon\MybbMigrator\Console\FixPmParseCommand;
use Ramon\MybbMigrator\Console\FixPseudoListsCommand;
use Ramon\MybbMigrator\Console\FixQuotesCommand;
use Ramon\MybbMigrator\Console\FixSignaturesCommand;
use Ramon\MybbMigrator\Console\FixSizeBbcodeCommand;
use Ramon\MybbMigrator\Console\FixSmiliesCommand;
use Ramon\MybbMigrator\Console\FixSpacingCommand;
use Ramon\MybbMigrator\Console\ApplyNicknamesCommand;
use Ramon\MybbMigrator\Console\FixUsernamesCommand;
use Ramon\MybbMigrator\Console\FixUserMentionsCommand;
use Ramon\MybbMigrator\Console\RestoreQuoteMentionsCommand;
use Ramon\MybbMigrator\Console\RestoreQuotesCommand;
use Ramon\MybbMigrator\Console\RevertIspoilerCommand;
use Ramon\MybbMigrator\Console\RevertMdStrikeSubCommand;
use Ramon\MybbMigrator\Console\RevertQuoteMentionsCommand;
use Ramon\MybbMigrator\Console\StripOrphanBbcodeCommand;
use Ramon\MybbMigrator\Console\MakeAdminCommand;
use Ramon\MybbMigrator\Console\MigrateAttachmentsCommand;
use Ramon\MybbMigrator\Console\MigrateAvatarsCommand;
use Ramon\MybbMigrator\Console\MigrateContentCommand;
use Ramon\MybbMigrator\Console\MigrateDiscussionViewsCommand;
use Ramon\MybbMigrator\Console\MigrateUserNotesCommand;
use Ramon\MybbMigrator\Console\MigrateForumPermsCommand;
use Ramon\MybbMigrator\Console\MigrateGroupsCommand;
use Ramon\MybbMigrator\Console\MigrateImagesCommand;
use Ramon\MybbMigrator\Console\MigratePermissionsCommand;
use Ramon\MybbMigrator\Console\MigrateLikesCommand;
use Ramon\MybbMigrator\Console\MigrateMessagesCommand;
use Ramon\MybbMigrator\Console\DropByobuMessagesCommand;
use Ramon\MybbMigrator\Console\CompactQuotesCommand;
use Ramon\MybbMigrator\Console\FixTapatalkEmojiCommand;
use Ramon\MybbMigrator\Console\MigratePollsCommand;
use Ramon\MybbMigrator\Console\MigratePrefixesCommand;
use Ramon\MybbMigrator\Console\MigrateReviewsCommand;
use Ramon\MybbMigrator\Console\MigrateSubscriptionsCommand;
use Ramon\MybbMigrator\Console\MigrateTagsCommand;
use Ramon\MybbMigrator\Console\MigrateTradeFeedbackCommand;
use Ramon\MybbMigrator\Console\MigrateUsersCommand;
use Ramon\MybbMigrator\Console\NormalizeBbcodeCommand;
use Ramon\MybbMigrator\Console\RebuildFormattingCommand;
use Ramon\MybbMigrator\Console\RecoverProtectedPostsCommand;
use Ramon\MybbMigrator\Console\ReimportSignaturesCommand;
use Ramon\MybbMigrator\Console\MigrateSignaturesCommand;
use Ramon\MybbMigrator\Console\OptimizeMediaCommand;
use Ramon\MybbMigrator\Console\TestBioRenderCommand;
use Ramon\MybbMigrator\Console\TestCredentialsCommand;
use Ramon\MybbMigrator\Console\WipeCommand;
use Ramon\MybbMigrator\Http\LegacyRedirectMiddleware;

return [
    (new Extend\Frontend('forum'))
        ->css(__DIR__ . '/less/signature.less'),

    // URLs do MyBB antigo (showthread.php, thread-1.html, forumdisplay.php…)
    // → 301 para o tópico, post, tag ou perfil migrado com o mesmo id.
    (new Extend\Middleware('forum'))
        // Antes do resolvedor de rotas, que responderia 404 a estes caminhos;
        // depois da sessão, para o destino respeitar o que o ator vê.
        ->insertBefore('flarum.forum.route_resolver', LegacyRedirectMiddleware::class),

    (new Extend\Frontend('admin'))
        ->css(__DIR__ . '/less/admin.less')
        ->js(__DIR__ . '/js/dist/admin.js'),

    new Extend\Locales(__DIR__ . '/locale'),

    (new Extend\Settings())
        ->default('mybb-migrator.old_site_url', 'https://damnfineshave.com')
        // Segundos sem heartbeat (mtime do log) até o painel considerar um passo
        // travado. Alto de propósito: operações silenciosas longas (COUNT/DELETE
        // em massa) não devem ser marcadas como falha nem reabrir o guard.
        ->default('mybb-migrator.stale_seconds', 600)
        // Idioma da SAÍDA dos comandos `mybb:*` — é ela que o console do painel
        // mostra. Vazio de propósito: segue o idioma padrão do fórum, sem uma
        // segunda configuração de idioma para manter em dia. Preencher aqui é
        // para quem quer o log num idioma diferente do fórum; `--locale=xx`
        // ganha de ambos, numa execução só.
        ->default('mybb-migrator.cli_locale', '')
        // --- Migração de imagens/anexos (aba "Imagens" do painel) ---
        // Hosts (ou prefixos de URL) cujas imagens viram arquivos locais. Vazio
        // = nada é internalizado sem --all-hosts, de propósito: um fórum antigo
        // referencia meio mundo, e baixar tudo às cegas é caro.
        ->default('mybb-migrator.image_hosts', '')
        // Orçamento padrão de um run — existe para poder testar com pouco antes
        // de soltar a migração inteira.
        ->default('mybb-migrator.image_limit', 50)
        ->default('mybb-migrator.image_max_mb', 200)
        ->default('mybb-migrator.image_max_file_mb', 10)
        // Otimização na ENTRADA. É a única hora barata de fazer: depois de
        // migrado, mudar o formato das imagens obriga a reescrever o XML de
        // milhares de posts. Padrões conservadores — 1600 px ainda atende o
        // lightbox em tela retina, e 82 de qualidade é o joelho da curva do WebP.
        ->default('mybb-migrator.image_optimize', 1)
        ->default('mybb-migrator.image_webp', 1)
        ->default('mybb-migrator.image_quality', 82)
        ->default('mybb-migrator.image_max_dim', 1600)
        // Ganho mínimo para trocar o arquivo. 5% evita reescrever um acervo
        // inteiro por causa de bytes; 0 troca sempre que o WebP não sair maior.
        ->default('mybb-migrator.image_min_gain', 5)
        // Ritmo de rede: sem isto, varrer centenas de imagens do mesmo host
        // (i.imgur.com) rende HTTP 429 em bloco.
        ->default('mybb-migrator.image_retries', 3)
        ->default('mybb-migrator.image_host_delay', 350)
        // IPs (ou proxies) por onde os downloads saem, em rodízio. Vazio = o IP
        // do próprio servidor. O ritmo é contado por host E por IP, então cada
        // endereço tem a sua cota no imgur — ver ExitPool.
        ->default('mybb-migrator.image_exit_ips', '')
        // Pasta `uploads` do MyBB, se acessível: evita depender do site antigo.
        ->default('mybb-migrator.attachments_dir', '')
        // Segundos de validade do cache de contagens (COUNT(*) no MyBB custa
        // segundos; sem cache a página do painel ficava presa esperando).
        ->default('mybb-migrator.counts_ttl', 300),

    (new Extend\Auth())
        ->addPasswordChecker('mybb-legacy', MybbPasswordChecker::class),

    (new Extend\Routes('api'))
        ->get('/mybb-migrator/status', 'mybb-migrator.status', StatusController::class)
        ->post('/mybb-migrator/connection', 'mybb-migrator.connection.save', SaveConnectionController::class)
        ->post('/mybb-migrator/test', 'mybb-migrator.connection.test', TestConnectionController::class)
        ->post('/mybb-migrator/detect-media', 'mybb-migrator.media.detect', DetectMediaController::class)
        ->post('/mybb-migrator/run', 'mybb-migrator.run', RunStepController::class)
        ->post('/mybb-migrator/cancel', 'mybb-migrator.cancel', CancelController::class)
        ->get('/mybb-migrator/log', 'mybb-migrator.log', LogController::class)
        ->get('/mybb-migrator/compare', 'mybb-migrator.compare', ComparePostController::class),

    (new Extend\Console())
        ->command(GuiRunCommand::class)
        ->command(WipeCommand::class)
        ->command(MigrateGroupsCommand::class)
        ->command(MigrateUsersCommand::class)
        ->command(MigrateAvatarsCommand::class)
        ->command(MigrateImagesCommand::class)
        ->command(MigrateAttachmentsCommand::class)
        ->command(OptimizeMediaCommand::class)
        ->command(MigrateTagsCommand::class)
        ->command(MigrateContentCommand::class)
        ->command(MigrateDiscussionViewsCommand::class)
        ->command(MigrateUserNotesCommand::class)
        ->command(MigrateLikesCommand::class)
        ->command(MigratePermissionsCommand::class)
        ->command(MigrateForumPermsCommand::class)
        ->command(FixCharsetCommand::class)
        ->command(FixEmojisCommand::class)
        ->command(FixQuotesCommand::class)
        ->command(FixUserMentionsCommand::class)
        ->command(RevertQuoteMentionsCommand::class)
        ->command(RestoreQuoteMentionsCommand::class)
        ->command(RevertMdStrikeSubCommand::class)
        ->command(RevertIspoilerCommand::class)
        ->command(RecoverProtectedPostsCommand::class)
        ->command(FixMentionSlugsCommand::class)
        ->command(FixDiscussionSlugsCommand::class)
        ->command(FixSizeBbcodeCommand::class)
        ->command(FixSmiliesCommand::class)
        ->command(FixSignaturesCommand::class)
        ->command(FixUsernamesCommand::class)
        ->command(ApplyNicknamesCommand::class)
        ->command(ReimportSignaturesCommand::class)
        ->command(MigrateSignaturesCommand::class)
        ->command(TestBioRenderCommand::class)
        ->command(NormalizeBbcodeCommand::class)
        ->command(FixPmParseCommand::class)
        ->command(FixPseudoListsCommand::class)
        ->command(FixFontBbcodeCommand::class)
        ->command(StripOrphanBbcodeCommand::class)
        ->command(FixControlCharsCommand::class)
        ->command(RebuildFormattingCommand::class)
        ->command(FixSpacingCommand::class)
        ->command(MakeAdminCommand::class)
        ->command(MigrateSubscriptionsCommand::class)
        ->command(MigrateMessagesCommand::class)
        ->command(DropByobuMessagesCommand::class)
        ->command(MigratePollsCommand::class)
        ->command(MigratePrefixesCommand::class)
        ->command(MigrateTradeFeedbackCommand::class)
        ->command(MigrateReviewsCommand::class)
        ->command(LocalizeReviewPhotosCommand::class)
        ->command(RefreshReviewsCommand::class)
        ->command(CompactQuotesCommand::class)
        ->command(RestoreQuotesCommand::class)
        ->command(FixTapatalkEmojiCommand::class)
        ->command(TestCredentialsCommand::class),
];
