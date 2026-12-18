<?php

namespace App\Filament\Resources\Tours\Pages;

use App\Filament\Resources\Tours\TourResource;
use Filament\Resources\Pages\EditRecord;

class EditTour extends EditRecord
{
    protected static string $resource = TourResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    public function getTitle(): string
    {
        $tour = $this->getRecord();

        return $tour->subject->name.' · Тур '.$tour->round;
    }

    protected function getHeaderActions(): array
    {
        return [TourResource::deleteAction()];
    }
}
