<?php

namespace App\Console\Commands;

use Database\Seeders\InitialSchedule2026;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

class SetSitePasswords extends Command
{
    protected $signature = 'sites:passwords {file : Локальный файл XLSX с колонками Логин и Пароль}
        {--also=* : Дополнительные файлы XLSX}
        {--mail-export : Взять логины до @ и столбец «Пароль от mail (запись видео)»}
        {--check : Проверить файлы и состав площадок без изменения базы}';

    protected $description = 'Установить первые пароли и открыть доступ площадкам РЭ 2026/27';

    public function handle(): int
    {
        $allowed = InitialSchedule2026::data()['sites'];
        $passwords = [];
        $mail = $this->option('mail-export');
        $domain = null;
        foreach ([$this->argument('file'), ...$this->option('also')] as $index => $file) {
            $this->line('Файл № '.($index + 1));
            $path = realpath($file);
            if (! $path || ! is_file($path) || ! is_readable($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xlsx') {
                $this->error('Укажите доступный файл XLSX.');

                return self::FAILURE;
            }
            $reader = new Reader;
            $before = count($passwords);
            $columns = null;
            try {
                $reader->open($path);
                foreach ($reader->getSheetIterator() as $sheet) {
                    foreach ($sheet->getRowIterator() as $line => $row) {
                        $cells = $row->toArray();
                        if (! $columns) {
                            $headers = array_map(fn (mixed $v): string => is_string($v) ? mb_strtolower(trim($v)) : '', $cells);
                            $columns = [array_search('логин', $headers, true), array_search($mail ? 'пароль от mail (запись видео)' : 'пароль', $headers, true)];
                            if (in_array(false, $columns, true)) {
                                $this->error('Заголовки не соответствуют выбранному формату.');

                                return self::FAILURE;
                            }

                            continue;
                        }
                        $login = trim((string) ($cells[$columns[0]] ?? ''));
                        $password = $cells[$columns[1]] ?? null;
                        if ($login === '' && ($password === null || $password === '')) {
                            continue;
                        }
                        if ($mail) {
                            if (! filter_var($login, FILTER_VALIDATE_EMAIL)) {
                                $this->error("Строка $line. Проверьте формат почтового логина.");

                                return self::FAILURE;
                            }
                            [$login,$suffix] = explode('@', $login, 2);
                            $domain ??= strtolower($suffix);
                            if ($domain !== strtolower($suffix)) {
                                $this->error("Строка $line. Почтовые домены различаются.");

                                return self::FAILURE;
                            }
                        }
                        if (! isset($allowed[$login]) || isset($passwords[$login]) || ! is_string($password) || mb_strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) {
                            $this->error("Строка $line. Проверьте логин, повтор строки и текстовый пароль (от 8 символов до 72 байт).");

                            return self::FAILURE;
                        }
                        $passwords[$login] = $password;
                    }
                    break;
                }
            } catch (Throwable) {
                $this->error('Не удалось прочитать первый лист Excel.');

                return self::FAILURE;
            } finally {
                $reader->close();
            }
            if (count($passwords) === $before) {
                $this->error('Нет паролей для загрузки.');

                return self::FAILURE;
            }
        }
        if ($this->option('check')) {
            $matches = DB::table('users')->whereIn('login', array_keys($passwords))->where('is_admin', false)->where('active', false)->pluck('login')->all();
            $this->info('Проверено строк — '.count($passwords).'. Подходящих площадок — '.count($matches).'. База не изменена.');

            return array_diff(array_keys($passwords), $matches) ? self::FAILURE : self::SUCCESS;
        }
        $hashes = array_map(fn (string $value): string => Hash::make($value), $passwords);
        unset($passwords);
        $success = DB::transaction(function () use ($hashes): bool {
            $sites = DB::table('users')->whereIn('login', array_keys($hashes))->where('is_admin', false)->where('active', false)->lockForUpdate()->pluck('id', 'login');
            if (array_diff_key($hashes, $sites->all())) {
                return false;
            }
            foreach ($sites as $login => $id) {
                DB::table('users')->where('id', $id)->update(['password' => $hashes[$login], 'active' => true, 'updated_at' => now()]);
            }

            return true;
        });
        if (! $success) {
            $this->error('Есть активные или отсутствующие площадки. Пароли не изменены.');

            return self::FAILURE;
        }
        $this->info('Открыт доступ площадкам — '.count($hashes));

        return self::SUCCESS;
    }
}
