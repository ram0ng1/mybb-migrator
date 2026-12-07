<?php

namespace Ramon\MybbMigrator\Console;

use Carbon\Carbon;
use Flarum\Console\AbstractCommand;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use Ramon\MybbMigrator\Support\UserNote;
use Symfony\Component\Console\Input\InputOption;

/**
 * Traz o bloco de notas pessoal do MyBB (`{prefix}users.notepad`, o "Notepad"
 * do Painel do Usuário) para a aba "Notas" do perfil do tema ramon/dfs
 * (tabela `dfs_user_notes`), sem tocar em mais nada.
 *
 * O uid do MyBB é o id do usuário no Flarum (mybb:users preserva o id), então
 * cada nota vai para a mesma pessoa. Usuários que não existem no Flarum são
 * pulados.
 *
 * Por padrão quem JÁ escreveu notas no fórum novo é pulado: o texto atual não
 * é sobrescrito. Com --replace a nota do MyBB substitui a atual. Rodar de novo
 * sem --replace é seguro (quem já tem nota é pulado).
 */
class MigrateUserNotesCommand extends AbstractCommand
{
    use MybbConnectionOptions;

    private const BATCH = 500;

    /** Mesmo teto da aba no tema; acima disso a nota é importada inteira, mas avisada. */
    private const THEME_LIMIT = 20000;

    public function __construct(
        protected ConnectionInterface $db,
        protected SettingsRepositoryInterface $settings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('mybb:user-notes')
            ->setDescription('Copy MyBB personal notepads (users.notepad) into the profile Notes tab (ramon/dfs). Touches nothing else; safe on a live forum.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Confirm the execution (writes dfs_user_notes).')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Read MyBB and report what would change, write nothing.')
            ->addOption('replace', null, InputOption::VALUE_NONE, 'Overwrite notes users already wrote in Flarum (default: keep them and skip those users).');
        $this->addMybbConnectionOptions();
    }

    protected function fire(): int
    {
        $dryRun = (bool) $this->input->getOption('dry-run');
        if (! $dryRun && ! $this->input->getOption('force')) {
            $this->error('Run with --force (or --dry-run to only count).');
            return 1;
        }

        if (! $this->db->getSchemaBuilder()->hasTable('dfs_user_notes')) {
            $this->error('dfs_user_notes does not exist. Update the theme with the profile Notes tab (ramon/dfs) and run `php flarum migrate` first.');
            return 1;
        }

        $replace = (bool) $this->input->getOption('replace');
        $mybb = $this->buildMybbDatabase($this->settings);
        $users = $mybb->table('users');

        $total = (int) $mybb->scalar("SELECT COUNT(*) FROM {$users} WHERE notepad IS NOT NULL AND notepad <> ''");
        $this->info("[mybb:user-notes] MyBB users with a notepad: {$total}" . ($dryRun ? ' (dry run)' : '') . ($replace ? ' (replace)' : ' (keep existing)'));

        $stats = ['written' => 0, 'kept' => 0, 'missing' => 0, 'empty' => 0, 'long' => 0];
        $read = 0;
        $batch = [];

        foreach ($mybb->cursor("SELECT uid, notepad FROM {$users} WHERE notepad IS NOT NULL AND notepad <> '' ORDER BY uid") as $row) {
            $read++;
            $text = UserNote::clean($row['notepad'] ?? '');

            if ($text === '') {
                $stats['empty']++;
                continue;
            }

            $batch[(int) $row['uid']] = $text;

            if (count($batch) >= self::BATCH) {
                $this->flush($batch, $replace, $dryRun, $stats);
                $batch = [];
                $this->info("  {$read}/{$total}");
            }
        }

        if ($batch !== []) {
            $this->flush($batch, $replace, $dryRun, $stats);
        }

        $this->info(($dryRun ? 'Would write' : 'Wrote') . " {$stats['written']} notes.");
        if ($stats['kept'] > 0) {
            $this->info("Kept {$stats['kept']} users who already have notes in Flarum (use --replace to overwrite).");
        }
        if ($stats['missing'] > 0) {
            $this->info("Skipped {$stats['missing']} notepads of users that are not in Flarum (not migrated or deleted).");
        }
        if ($stats['empty'] > 0) {
            $this->info("Skipped {$stats['empty']} notepads that were only whitespace.");
        }
        if ($stats['long'] > 0) {
            $this->info("{$stats['long']} notes are longer than the theme's " . number_format(self::THEME_LIMIT) . "-character limit: imported whole, but the user has to shorten them before saving changes.");
        }

        return 0;
    }

    /**
     * @param array<int, string> $batch uid => texto
     * @param array<string, int> $stats
     */
    private function flush(array $batch, bool $replace, bool $dryRun, array &$stats): void
    {
        $ids = array_keys($batch);
        $existingUsers = $this->db->table('users')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $withNotes = $replace ? [] : $this->db->table('dfs_user_notes')->whereIn('user_id', $ids)->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        $stats['missing'] += count($ids) - count($existingUsers);
        $now = Carbon::now();

        foreach ($existingUsers as $id) {
            if (in_array($id, $withNotes, true)) {
                $stats['kept']++;
                continue;
            }

            $text = $batch[$id];
            if (mb_strlen($text) > self::THEME_LIMIT) {
                $stats['long']++;
            }
            $stats['written']++;

            if (! $dryRun) {
                $this->db->table('dfs_user_notes')->updateOrInsert(
                    ['user_id' => $id],
                    ['content' => $text, 'updated_at' => $now],
                );
            }
        }
    }
}
