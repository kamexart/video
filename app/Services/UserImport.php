<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\CSV;
use OpenSpout\Reader\XLSX;

class UserImport
{
    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }

    public function import(UploadedFile $file): int
    {
        $path = $file->getRealPath();
        if (strtolower($file->getClientOriginalExtension()) === 'xlsx') {
            $reader = new XLSX\Reader;
        } else {
            $options = new CSV\Options;
            $line = file_get_contents($path, false, null, 0, 1024);
            $header = strtok($line, "\r\n") ?: '';
            $options->FIELD_DELIMITER = str_contains($header, ';') ? ';' : ',';
            $reader = new CSV\Reader($options);
        }
        $users = [];
        $columns = [];
        try {
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $index => $row) {
                    $cells = $row->toArray();
                    if (! $columns) {
                        $header = array_map(fn ($v) => mb_strtolower(trim((string) $v)), $cells);
                        foreach (['login' => ['login', 'логин'], 'password' => ['password', 'пароль'], 'name' => ['name', 'имя', 'площадка', 'название площадки']] as $key => $names) {
                            $position = array_key_first(array_intersect($header, $names));
                            if ($position === null) {
                                $this->invalid('Проверьте заголовки столбцов в первой строке.');
                            }
                            $columns[$key] = $position;
                        }

                        continue;
                    }
                    $login = trim((string) ($cells[$columns['login']] ?? ''));
                    $name = trim((string) ($cells[$columns['name']] ?? ''));
                    $password = (string) ($cells[$columns['password']] ?? '');
                    if ($login === '' && $name === '' && $password === '') {
                        continue;
                    }
                    if (! preg_match(VideoPath::SITE_LOGIN, $login) || $name === '' || mb_strlen($name) > 200 || ! mb_check_encoding($name, 'UTF-8') || strlen($password) > 72 || mb_strlen($password) < 8 || str_contains($password, "\0")) {
                        $this->invalid("Строка $index. Проверьте логин, пароль и название площадки. В логине разрешены латинские буквы, цифры и подчёркивание.");
                    }
                    if (isset($users[$login])) {
                        $this->invalid("Строка $index. Логин повторяется.");
                    }
                    $users[$login] = compact('login', 'name', 'password');
                    if (count($users) > 1000) {
                        $this->invalid('За один раз можно добавить не более 1000 площадок.');
                    }
                }
                break;
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            $this->invalid('Не удалось прочитать файл. Используйте XLSX или CSV в UTF-8.');
        } finally {
            $reader->close();
        }
        if (! $users) {
            $this->invalid('В файле нет площадок.');
        }
        $existing = User::whereIn('login', array_keys($users))->value('login');
        if ($existing !== null) {
            $this->invalid("Логин «{$existing}» уже занят. Существующие записи не изменены.");
        }
        $records = [];
        foreach ($users as $user) {
            $records[] = [...$user, 'password' => Hash::make($user['password']), 'created_at' => now(), 'updated_at' => now()];
        }
        DB::transaction(function () use ($records): void {
            foreach (array_chunk($records, 100) as $chunk) {
                User::insert($chunk);
            }
        });

        return count($records);
    }
}
