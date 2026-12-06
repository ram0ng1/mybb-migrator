<?php

namespace Ramon\MybbMigrator\Support;

/**
 * Regra do mybb:discussion-views para o novo `discussions.view_count`.
 */
final class ViewCount
{
    /** Soma as views do MyBB às que o Flarum já contou, ou substitui com $replace. */
    public static function merge(int $mybbViews, int $current, bool $replace): int
    {
        $mybbViews = max(0, $mybbViews);

        return $replace ? $mybbViews : max(0, $current) + $mybbViews;
    }
}
