<?php

namespace App\Services;

use App\Models\Tour;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\CSV;
use OpenSpout\Reader\XLSX;
use Throwable;

class AssignmentImport
{
    private function invalid(string $reason): never
    {
        throw ValidationException::withMessages(['file' => $reason]);
    }

    /** @return list<string> */
    private function logins(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $names = [];
        $column = null;
        $first = true;
        if (strtolower($file->getClientOriginalExtension()) === 'xlsx') {
            $reader = new XLSX\Reader;
        } else {
            $options = new CSV\Options;
            $header = strtok(file_get_contents($path, false, null, 0, 1024), "\r\n") ?: '';
            $options->FIELD_DELIMITER = str_contains($header, ';') ? ';' : (str_contains($header, "\t") ? "\t" : ',');
            $reader = new CSV\Reader($options);
        }
        try {
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $index => $row) {
                    if ($index > 10001) {
                        $this->invalid('Максимум 10 000 строк за один импорт.');
                    }
                    $values = $row->toArray();
                    if ($first) {
                        $first = false;
                        foreach ($values as $key => $value) {
                            if (is_string($value) && in_array(mb_strtolower(trim($value)), ['login', 'логин'], true)) {
                                $column = $key;

                                continue 2;
                            }
                        }
                    }
                    if ($column === null && count(array_filter($values, fn ($v) => $v !== null && $v !== '')) > 1) {
                        $this->invalid('Для файла с несколькими столбцами укажите заголовок «Логин».');
                    }
                    $login = trim((string) ($values[$column ?? 0] ?? ''));
                    if ($login === '') {
                        if (count(array_filter($values, fn ($v) => $v !== null && $v !== '')) > 0) {
                            $this->invalid("Строка $index. Нет логина.");
                        }

                        continue;
                    }
                    if (! preg_match(VideoPath::SITE_LOGIN, $login)) {
                        $this->invalid("Строка $index. Проверьте логин. Разрешены латинские буквы, цифры и подчёркивание.");
                    }
                    $names[strtolower($login)] = $login;
                }
                break;
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->invalid('Не удалось прочитать файл. Используйте XLSX, CSV или TXT в UTF-8.');
        } finally {
            $reader->close();
        }
        if (! $names) {
            $this->invalid('В файле нет логинов.');
        }

        return array_values($names);
    }

    /** @return array{added:int,existing:int} */
    public function assign(UploadedFile $file, Tour $tour): array
    {
        $logins = $this->logins($file);

        return DB::transaction(function () use ($logins, $tour): array {
            $tour = Tour::lockForUpdate()->findOrFail($tour->id);
            $lookup = array_map('strtolower', $logins);
            $users = User::where('active', true)->where('is_admin', false)
                ->whereIn(DB::raw('LOWER(login)'), $lookup)->orderBy('id')->lockForUpdate()->get(['id', 'login'])
                ->keyBy(fn (User $user) => strtolower($user->login));
            $missing = array_diff($lookup, $users->keys()->all());
            if ($missing) {
                $list = implode(', ', array_slice($missing, 0, 12));
                $this->invalid('Нет активных площадок для логинов — '.$list.(count($missing) > 12 ? ' и ещё '.(count($missing) - 12) : '').'. Назначения не изменены.');
            }
            $ids = $users->pluck('id');
            $changes = $tour->users()->syncWithoutDetaching($ids);
            $added = count($changes['attached']);

            return ['added' => $added, 'existing' => $ids->count() - $added];
        }, 3);
    }
}
