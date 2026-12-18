<?php

namespace App\Http\Controllers;

use App\Models\Tour;
use DateTimeImmutable;
use Illuminate\Http\Request;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExcelTemplateController extends Controller
{
    public function __invoke(Request $request, string $type): StreamedResponse
    {
        abort_unless($request->user()->is_admin, 403);
        [$title,$headers,$widths] = match ($type) {
            'schedule' => ['Расписание', ['Предмет', 'Дата проведения'], [72, 34]],
            'sites' => ['Площадки', ['Логин', 'Пароль', 'Площадка'], [28, 32, 60]],
            'distribution' => ['Распределение', ['Логин'], [32]],
            'tours' => ['Туры', ['Предмет', 'Дата проведения', 'Тур'], [72, 25, 12]],
        };

        return response()->streamDownload(function () use ($type, $title, $headers, $widths): void {
            $options = new Options;
            foreach ($widths as $index => $width) {
                $options->setColumnWidth($width, $index + 1);
            }
            $writer = new Writer($options);
            $writer->openToFile('php://output');
            try {
                $writer->getCurrentSheet()->setName($title);
                $header = (new Style)->setFontBold()->setBackgroundColor('EBE9FF');
                $writer->addRow(Row::fromValues($headers, $header));
                $date = (new Style)->setFormat('dd"."mm"."yyyy');
                if ($type === 'tours') {
                    foreach (Tour::with('subject')->orderBy('held_on')->orderBy('subject_id')->get() as $tour) {
                        $writer->addRow(Row::fromValuesWithStyles([$tour->subject->name, new DateTimeImmutable($tour->held_on->toDateString()), $tour->round], null, [1 => $date]));
                    }
                } else {
                    $text = (new Style)->setFormat('@');
                    $styles = array_fill(0, count($headers), $text);
                    if ($type === 'schedule') {
                        $styles[1] = $date;
                    }
                    for ($i = 0; $i < 100; $i++) {
                        $writer->addRow(Row::fromValuesWithStyles(array_fill(0, count($headers), null), null, $styles));
                    }
                }
            } finally {
                $writer->close();
            }
        }, $type.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
