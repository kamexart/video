<?php

namespace App\Services;

use App\Models\Subject;
use App\Models\Tour;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

class TourSchedule
{
    private const MONTHS = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

    private const ALIASES = [
        'основы безопасности и защиты родины' => 'обзр',
        'искусство (мхк)' => 'искусство',
        'информатика (ии, иб, рт, прог)' => 'информатика',
        'труд (технология)' => 'технология',
        'труд' => 'технология',
        'мхк' => 'искусство',
    ];

    private const PROFILES = [
        'информатика' => [
            'прог' => 'программирование',
            'ии' => 'искусственный интеллект',
            'иб' => 'информационная безопасность',
            'рт' => 'робототехника',
        ],
        'технология' => [
            'кддит' => 'культура дома, дизайн и технологии',
            'ттитт' => 'техника, технологии и техническое творчество',
        ],
    ];

    /** @return list<string> */
    private function subjectNames(string $name): array
    {
        $name = self::ALIASES[$name] ?? $name;
        if (isset(self::PROFILES[$name])) {
            return array_map(fn (string $profile): string => "$name ($profile)", array_values(self::PROFILES[$name]));
        }
        if (preg_match('/^(информатика|технология|труд \(технология\))\s*\((.+)\)$/u', $name, $parts)) {
            $base = self::ALIASES[$parts[1]] ?? $parts[1];
            $profile = self::PROFILES[$base][trim($parts[2])] ?? trim($parts[2]);

            return ["$base ($profile)"];
        }

        return [$name];
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }

    private function clean(mixed $value): string
    {
        return is_string($value) ? trim(preg_replace('/\s+/u', ' ', mb_strtolower($value))) : '';
    }

    /** @return list<string> */
    private function dates(mixed $value, int $season, int $line): array
    {
        $text = $value instanceof DateTimeInterface ? $value->format('d.m.Y') : $this->clean($value);
        if ($text === '' || mb_strlen($text) > 500) {
            $this->invalid("Строка $line. Укажите дату Excel или текст, например «11, 12 января».");
        }
        $dates = [];
        $month = null;
        foreach (array_reverse(preg_split('/\s*(?:,|;| и )\s*/u', $text)) as $part) {
            $givenYear = null;
            if (preg_match('/^(\d{1,2})\.(\d{1,2})(?:\.(\d{4}))?$/D', $part, $m)) {
                $day = (int) $m[1];
                $month = (int) $m[2];
                $givenYear = $m[3] ?? null;
            } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $part, $m)) {
                $day = (int) $m[3];
                $month = (int) $m[2];
                $givenYear = $m[1];
            } elseif (preg_match('/^(\d{1,2})(?: ([а-я]+)(?: (\d{4})(?: г\.?)?)?)?$/u', $part, $m)) {
                $day = (int) $m[1];
                if (isset($m[2])) {
                    $index = array_search($m[2], self::MONTHS, true);
                    $month = $index === false ? null : $index + 1;
                }
                $givenYear = $m[3] ?? null;
            } else {
                $this->invalid("Строка $line. Не удалось распознать дату «$part».");
            }
            $year = $season + ($month < 9 ? 1 : 0);
            if (! $month || ! checkdate($month, $day, $year)) {
                $this->invalid("Строка $line. Проверьте дату «$text».");
            }
            if ($givenYear !== null && (int) $givenYear !== $year) {
                $this->invalid("Строка $line. Дата «$part» не входит в выбранный учебный год.");
            }
            $dates[] = sprintf('%04d-%02d-%02d', $year, $month, $day);
        }

        return $dates;
    }

    /** @return array<string,array{subject_id:int,name:string,held_on:string,round:int}> */
    public function read(UploadedFile $file, int $season): array
    {
        $subjects = Subject::all()->keyBy(fn (Subject $subject): string => $this->clean($subject->name));
        $options = new Options;
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $reader = new Reader($options);
        $groups = [];
        $columns = null;
        try {
            $reader->open($file->getRealPath());
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $line => $row) {
                    if ($line > 1000) {
                        $this->invalid('В расписании больше 1000 строк.');
                    }
                    $values = $row->toArray();
                    if (! $columns) {
                        $headers = array_map($this->clean(...), $values);
                        $subjectColumn = array_search('предмет', $headers, true);
                        $dateColumns = array_keys(array_intersect($headers, ['дата', 'дата проведения', 'даты', 'даты проведения']));
                        if ($subjectColumn !== false && count($dateColumns) === 1) {
                            $columns = [$subjectColumn, $dateColumns[0]];
                        }

                        continue;
                    }
                    $name = $this->clean($values[$columns[0]] ?? null);
                    $value = $values[$columns[1]] ?? null;
                    if ($name === '' && ($value === null || $value === '') && ! array_filter($values, fn ($v): bool => $v !== null && $v !== '')) {
                        continue;
                    }
                    $dates = $this->dates($value, $season, $line);
                    foreach ($this->subjectNames($name) as $subjectName) {
                        $subject = $subjects->get($subjectName);
                        if (! $subject) {
                            $this->invalid("Строка $line. Проверьте предмет «$subjectName» в справочнике.");
                        }
                        foreach ($dates as $date) {
                            if (isset($groups[$subject->id][$date])) {
                                $this->invalid("Строка $line. Повтор даты $date у предмета «$subject->name».");
                            }
                            $groups[$subject->id][$date] = $subject->name;
                        }
                    }
                }
                break;
            }
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable) {
            $this->invalid('Не удалось прочитать файл. Сохраните таблицу в формате XLSX.');
        } finally {
            $reader->close();
        }
        if (! $columns || ! $groups) {
            $this->invalid('На первом листе нужны столбцы «Предмет» и «Дата проведения» и хотя бы одна строка с датой.');
        }

        return $this->numberRounds($groups);
    }

    public function replace(UploadedFile $file, int $season): int
    {
        $rows = $this->read($file, $season);

        return DB::transaction(function () use ($rows): int {
            Tour::query()->delete();
            $now = now();
            foreach (array_chunk($rows, 100) as $chunk) {
                Tour::insert(array_map(function (array $row) use ($now): array {
                    unset($row['name']);

                    return $row + ['created_at' => $now, 'updated_at' => $now];
                }, $chunk));
            }

            return count($rows);
        }, 3);
    }

    /** @param array<int,array<string,string>> $groups */
    private function numberRounds(array $groups): array
    {
        $rows = [];
        foreach ($groups as $id => $dates) {
            ksort($dates);
            $round = 0;
            foreach ($dates as $date => $name) {
                $round++;
                if ($round > 99) {
                    $this->invalid("Больше 99 туров у предмета «$name».");
                }
                $rows["$id-$round-$date"] = ['subject_id' => $id, 'name' => $name, 'held_on' => $date, 'round' => $round];
            }
        }

        return collect($rows)->sortBy([['held_on', 'asc'], ['subject_id', 'asc']])->all();
    }
}
