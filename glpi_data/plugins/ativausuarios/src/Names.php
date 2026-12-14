<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativausuarios;

/** Nomes, e-mail sugerido e senha temporaria das contas novas. */
final class Names
{
    private const SMALL = ['da', 'de', 'do', 'das', 'dos', 'e'];

    public static function ascii(string $s): string
    {
        $t = \Normalizer::normalize($s, \Normalizer::FORM_D);
        return (string) preg_replace('/\p{Mn}+/u', '', $t === false ? $s : $t);
    }

    /** "JOAO DA SILVA" -> "Joao da Silva" (mantem acentos). */
    public static function title(string $s): string
    {
        $s = trim((string) preg_replace('/\s+/u', ' ', $s));
        if ($s === '') {
            return '';
        }
        $words = explode(' ', mb_strtolower($s));
        foreach ($words as $i => $w) {
            $words[$i] = ($i > 0 && in_array($w, self::SMALL, true)) ? $w : mb_convert_case($w, MB_CASE_TITLE);
        }
        return implode(' ', $words);
    }

    /** @return array{0: string, 1: string} primeiro e ultimo nome */
    public static function firstLast(string $full): array
    {
        $parts = array_values(array_filter(explode(' ', self::title($full)), static fn ($w) => $w !== '' && !in_array($w, self::SMALL, true)));
        if ($parts === []) {
            return ['', ''];
        }
        return [$parts[0], $parts[count($parts) - 1]];
    }

    /** Parte local do e-mail: so a-z, 0-9 e ponto. */
    public static function clean(string $s): string
    {
        $s = strtolower(self::ascii(trim($s)));
        $s = (string) preg_replace('/[^a-z0-9.]+/', '', $s);
        return trim((string) preg_replace('/\.{2,}/', '.', $s), '.');
    }

    /** primeiro.ultimo */
    public static function login(string $full): string
    {
        [$first, $last] = self::firstLast($full);
        return self::clean($first . ($last !== '' && $last !== $first ? '.' . $last : ''));
    }

    public static function upn(string $local): string
    {
        $local = self::clean(explode('@', $local)[0]);
        return $local === '' ? '' : $local . '@' . UsersConfig::domain();
    }

    /** "Primeiro Ultimo - Ativa Locação" */
    public static function displayName(string $full): string
    {
        [$first, $last] = self::firstLast($full);
        $name = trim($first . ($last !== '' && $last !== $first ? ' ' . $last : ''));
        $company = UsersConfig::get('company');
        return $company !== '' ? $name . ' - ' . $company : $name;
    }

    /** Senha forte com minuscula, maiuscula, numero e simbolo (sem caracteres que confundem). */
    public static function password(int $length = 12): string
    {
        $sets = ['abcdefghijkmnpqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789', '!@#$%*'];
        $all = implode('', $sets);
        $chars = [];
        foreach ($sets as $set) {
            $chars[] = $set[random_int(0, strlen($set) - 1)];
        }
        while (count($chars) < $length) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }
        return implode('', $chars);
    }
}
