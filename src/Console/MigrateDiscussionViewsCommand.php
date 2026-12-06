<?php

namespace Ramon\MybbMigrator\Console;

use Flarum\Console\AbstractCommand;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use Ramon\MybbMigrator\Support\ViewCount;
use Symfony\Component\Console\Input\InputOption;

/**
 * Preenche `discussions.view_count` com as visualizações dos tópicos do MyBB
 * (`{prefix}threads.views`), sem tocar em mais nada.
 *
 * O mybb:content já copia esse número, mas só quando a coluna existe na hora da
 * migração: ela é criada pelo tema que exibe as views (ramon/dfs). Se o tema foi
 * ativado depois, as views antigas ficaram de fora e a contagem começou do zero.
 * Este comando recupera esses números num fórum já migrado e em uso.
 *
 * Por padrão o valor do MyBB é somado ao que o Flarum já contou desde a
 * migração (não perde as views novas). Com --replace, o valor do MyBB substitui
 * o atual. Rodar duas vezes sem --replace soma duas vezes: use --replace para
 * repetir.
 */
class MigrateDiscussionViewsCommand extends AbstractCommand
{
    use MybbConnectionOptions;

    private const BATCH = 1000;

    public function __construct(
        protected ConnectionInterface $db,
        protected SettingsRepositoryInterface $settings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('mybb:discussion-views')
            ->setDescription('Copy MyBB thread views (threads.views) into discussions.view_count. Touches nothing else; safe on a live forum.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Confirm the execution (writes discussions.view_count).')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Read MyBB and report what would change, write nothing.')
            ->addOption('replace', null, InputOption::VALUE_NONE, 'Overwrite the current count with the MyBB value instead of adding to it (use it to run the command again).');
        $this->addMybbConnectionOptions();
    }

    protected function fire(): int
    {
        $dryRun = (bool) $this->input->getOption('dry-run');
        if (! $dryRun && ! $this->input->getOption('force')) {
            $this->error('Run with --force (or --dry-run to only count).');
            return 1;
        }

        if (! $this->db->getSchemaBuilder()->hasColumn('discussions', 'view_count')) {
            $this->error('discussions.view_count does not exist. Enable the theme that tracks views (ramon/dfs) and run `php flarum migrate` first.');
            return 1;
        }

        $replace = (bool) $this->input->getOption('replace');
        $mybb = $this->buildMybbDatabase($this->settings);
        $threads = $mybb->table('threads');

        $total = (int) $mybb->scalar("SELECT COUNT(*) FROM {$threads} WHERE views > 0");
        $this->info("[mybb:discussion-views] MyBB threads with views: {$total}" . ($dryRun ? ' (dry run)' : '') . ($replace ? ' (replace)' : ' (add)'));

        $updated = 0; $missing = 0; $views = 0; $read = 0; $batch = [];

        foreach ($mybb->cursor("SELECT tid, views FROM {$threads} WHERE views > 0 ORDER BY tid") as $row) {
            $batch[(int) $row['tid']] = (int) $row['views'];
            $read++;

            if (count($batch) >= self::BATCH) {
                $this->flush($batch, $replace, $dryRun, $updated, $missing, $views);
                $batch = [];
                $this->info("  {$read}/{$total}");
            }
        }

        if ($batch !== []) {
            $this->flush($batch, $replace, $dryRun, $updated, $missing, $views);
        }

        $this->info(($dryRun ? 'Would update' : 'Updated') . " {$updated} discussions ({$views} MyBB views).");
        if ($missing > 0) {
            $this->info("Skipped {$missing} threads that are not discussions in Flarum (not migrated or deleted).");
        }

        return 0;
    }

    /**
     * Aplica um lote: um UPDATE com CASE por lote, só nas discussões que existem.
     *
     * @param array<int, int> $batch tid => views do MyBB
     */
    private function flush(array $batch, bool $replace, bool $dryRun, int &$updated, int &$missing, int &$views): void
    {
        $current = $this->db->table('discussions')
            ->whereIn('id', array_keys($batch))
            ->pluck('view_count', 'id')
            ->all();

        $missing += count($batch) - count($current);

        $cases = [];
        $bindings = [];
        foreach ($current as $id => $count) {
            $cases[] = 'WHEN ? THEN ?';
            $bindings[] = (int) $id;
            $bindings[] = ViewCount::merge($batch[(int) $id], (int) $count, $replace);
            $views += $batch[(int) $id];
        }

        $updated += count($current);

        if ($dryRun || $cases === []) {
            return;
        }

        $ids = array_map('intval', array_keys($current));
        $table = $this->db->getTablePrefix() . 'discussions';
        $this->db->update(
            "UPDATE `{$table}` SET `view_count` = CASE `id` " . implode(' ', $cases) . ' ELSE `view_count` END WHERE `id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_merge($bindings, $ids),
        );
    }
}
