<?php

namespace Ramon\MybbMigrator\Console;

use Flarum\Console\AbstractCommand;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use Ramon\MybbMigrator\MybbDatabase;
use Ramon\MybbMigrator\Support\ThreadPrefix;
use Symfony\Component\Console\Input\InputOption;

/**
 * Migra os prefixos de tópico do MyBB (`{prefix}threadprefixes` e a coluna
 * `{prefix}threads.prefix`) para a extensão Rubric (ernestdefoe/rubric):
 * `rubric_prefixes` e `discussions.rubric_prefix_id`.
 *
 * Não apaga nada. Um prefixo que já existe no Rubric (mesmo slug ou mesmo
 * nome, ex.: criado à mão no admin) é reaproveitado como está, e uma
 * discussão que já tem prefixo é mantida — `--overwrite` troca pelo do MyBB.
 * Por isso pode ser rodado de novo sem duplicar nada.
 *
 * Fóruns viram tags com o mesmo id (mybb:tags) e threads viram discussões com
 * o mesmo id (mybb:content), então nada precisa de tabela de mapeamento.
 */
class MigratePrefixesCommand extends AbstractCommand
{
    use MybbConnectionOptions;

    private const CHUNK = 1000;

    public function __construct(
        protected ConnectionInterface $db,
        protected SettingsRepositoryInterface $settings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('mybb:prefixes')
            ->setDescription('Migrate MyBB thread prefixes to Rubric (ernestdefoe/rubric).')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Confirm the run.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview changes without writing.')
            ->addOption('overwrite', null, InputOption::VALUE_NONE, 'Replace a prefix already set on a discussion with the MyBB one.');

        $this->addMybbConnectionOptions();
    }

    protected function fire(): int
    {
        if (! $this->input->getOption('force')) {
            $this->error('Run with --force.');
            return 1;
        }

        $schema = $this->db->getSchemaBuilder();

        if (! $schema->hasTable('rubric_prefixes') || ! $schema->hasColumn('discussions', 'rubric_prefix_id')) {
            $this->error('Rubric (ernestdefoe/rubric) is not installed or not enabled: enable it and run `php flarum migrate` first.');
            return 1;
        }

        $dryRun = (bool) $this->input->getOption('dry-run');
        $overwrite = (bool) $this->input->getOption('overwrite');
        $mybb = $this->buildMybbDatabase($this->settings);

        if ($dryRun) {
            $this->info('*** DRY-RUN: nothing will be written ***');
        }

        try {
            $rows = $mybb->select(
                'SELECT pid, prefix, displaystyle, forums, `groups` FROM ' . $mybb->table('threadprefixes') . ' ORDER BY pid'
            )->fetchAll();
        } catch (\Throwable $e) {
            $this->error('Could not read ' . $mybb->table('threadprefixes') . ': ' . $e->getMessage());
            return 1;
        }

        if ($rows === []) {
            $this->info('No thread prefixes in MyBB. Nothing to do.');
            return 0;
        }

        $map = $this->syncPrefixes($rows, $dryRun);
        $this->assignDiscussions($mybb, $map, $dryRun, $overwrite);

        $this->info($dryRun ? 'Dry-run finished.' : 'Done.');

        return 0;
    }

    /**
     * Cria no Rubric os prefixos que ainda não existem e devolve
     * pid do MyBB => id no Rubric (no dry-run, os novos ficam com id 0).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, int>
     */
    protected function syncPrefixes(array $rows, bool $dryRun): array
    {
        $bySlug = [];
        $byName = [];

        foreach ($this->db->table('rubric_prefixes')->get(['id', 'name', 'slug']) as $p) {
            $bySlug[(string) $p->slug] = (int) $p->id;
            $byName[mb_strtolower((string) $p->name)] = (int) $p->id;
        }

        $tagIds = $this->db->table('tags')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $position = (int) $this->db->table('rubric_prefixes')->max('position');
        $now = date('Y-m-d H:i:s');

        $map = [];
        $created = 0;
        $reused = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $pid = (int) $row['pid'];
            $displayStyle = (string) ($row['displaystyle'] ?? '');
            $name = ThreadPrefix::name((string) ($row['prefix'] ?? ''), $displayStyle);

            if ($name === '') {
                $this->info("  skipped prefix #{$pid}: empty name");
                $skipped++;
                continue;
            }

            $slug = ThreadPrefix::slug($name);
            $existing = $bySlug[$slug] ?? $byName[mb_strtolower($name)] ?? null;

            if ($existing !== null) {
                $map[$pid] = $existing;
                $reused++;
                $this->info("  #{$pid} \"{$name}\" → existing Rubric prefix #{$existing}");
                continue;
            }

            // Dois prefixos do MyBB com slugs diferentes podem colidir depois de
            // truncados; desambigua como o mybb:tags faz.
            $base = $slug;
            for ($i = 2; isset($bySlug[$slug]); $i++) {
                $slug = mb_substr($base, 0, 70) . '-' . $i;
            }

            $color = ThreadPrefix::color($displayStyle);
            $tags = ThreadPrefix::tagIds((string) ($row['forums'] ?? ''), $tagIds);
            $staffOnly = ThreadPrefix::staffOnly((string) ($row['groups'] ?? ''));

            $id = 0;

            if (! $dryRun) {
                $id = (int) $this->db->table('rubric_prefixes')->insertGetId([
                    'name'       => $name,
                    'slug'       => $slug,
                    'color'      => $color,
                    'icon'       => null,
                    'staff_only' => $staffOnly,
                    'tag_ids'    => $tags === [] ? null : json_encode($tags),
                    'position'   => ++$position,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $bySlug[$slug] = $id;
            $byName[mb_strtolower($name)] = $id;
            $map[$pid] = $id;
            $created++;

            $this->info(sprintf(
                '  #%d "%s" → %s %s%s, tags: %s',
                $pid,
                $name,
                $dryRun ? 'would create' : "created #{$id}",
                $color,
                $staffOnly ? ', staff only' : '',
                $tags === [] ? 'all' : implode(',', $tags),
            ));
        }

        $this->info(sprintf('Prefixes: %d created, %d already existed, %d skipped', $created, $reused, $skipped));

        return $map;
    }

    /** @param array<int, int> $map pid do MyBB => id no Rubric */
    protected function assignDiscussions(MybbDatabase $mybb, array $map, bool $dryRun, bool $overwrite): void
    {
        $assigned = 0;
        $kept = 0;
        $missing = 0;

        foreach ($map as $pid => $prefixId) {
            $tids = [];

            foreach ($mybb->cursor('SELECT tid FROM ' . $mybb->table('threads') . ' WHERE prefix = ?', [$pid]) as $row) {
                $tids[] = (int) $row['tid'];
            }

            foreach (array_chunk($tids, self::CHUNK) as $chunk) {
                $found = (int) $this->db->table('discussions')->whereIn('id', $chunk)->count();
                $missing += count($chunk) - $found;

                $query = $this->db->table('discussions')->whereIn('id', $chunk);

                if (! $overwrite) {
                    $query->whereNull('rubric_prefix_id');
                }

                if ($dryRun || $prefixId === 0) {
                    $n = (int) $query->count();
                } else {
                    // Já com o mesmo prefixo não conta como mudança.
                    $n = (int) $query->where(function ($q) use ($prefixId) {
                        $q->whereNull('rubric_prefix_id')->orWhere('rubric_prefix_id', '!=', $prefixId);
                    })->update(['rubric_prefix_id' => $prefixId]);
                }

                $assigned += $n;
                $kept += $found - $n;
            }
        }

        $this->info(sprintf(
            'Discussions: %d %s, %d kept their current prefix, %d threads not found in Flarum',
            $assigned,
            $dryRun ? 'would get a prefix' : 'got a prefix',
            $kept,
            $missing,
        ));
    }
}
