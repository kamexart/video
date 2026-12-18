<?php

namespace App\Filament\Resources\Tours\Pages;

use App\Filament\Resources\Tours\TourResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTour extends CreateRecord
{
    protected static string $resource = TourResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    public function getTitle(): string
    {
        return 'Добавить тур';
    }

    protected function getRedirectUrl(): string
    {
        return TourResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
