<?php

namespace App\Services;

use App\Models\Tour;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class VideoPath
{
    public const SITE_LOGIN = '/^(?!(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$)[a-z0-9_]{1,64}$/iD';

    public static function key(Tour $tour, User $site, string $filename): string
    {
        $login = $site->login;
        if (! preg_match(self::SITE_LOGIN, $login)) {
            throw ValidationException::withMessages(['login' => 'Обратитесь к администратору для изменения логина площадки.']);
        }
        $subject = self::component($tour->subject->name, 64);
        $stem = self::component(pathinfo($filename, PATHINFO_FILENAME), 68);
        $suffix = Str::lower(Str::random(12));
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return implode('/', [
            'Видео олимпиады', $tour->held_on->format('Y-m-d'), $subject,
            'Тур '.$tour->round, $login, "$stem [$suffix].$ext",
        ]);
    }

    private static function component(string $value, int $limit): string
    {
        $clean = preg_replace('/[^\pL\pN (),_.-]+/u', '_', $value);
        $clean = trim(mb_substr($clean, 0, $limit), ' .');
        if ($clean === '' || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\.|$)/i', $clean)) {
            return '_'.$clean;
        }

        return $clean;
    }
}
