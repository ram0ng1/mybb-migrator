<?php

namespace Ramon\MybbMigrator\Support;

/**
 * Texto do bloco de notas do MyBB (`users.notepad`, no Painel do Usuário) no
 * formato do bloco de notas do perfil do tema (ramon/dfs, `dfs_user_notes`).
 *
 * É texto puro dos dois lados (o MyBB só escapa na hora de mostrar), então não
 * há BBCode a converter: só o reparo de mojibake do fórum (Charset::fix) e as
 * mesmas regras que o tema aplica ao gravar — quebras de linha "\n", sem
 * caracteres de controle e sem espaço sobrando no fim.
 */
final class UserNote
{
    public static function clean(?string $value): string
    {
        $value = Charset::fix((string) $value);
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';

        return rtrim($value);
    }
}
