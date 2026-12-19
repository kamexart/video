<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\User;
use App\Services\VideoPath;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $modelLabel = 'площадка';

    protected static ?string $pluralModelLabel = 'Площадки';

    protected static ?int $navigationSort = 2;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('is_admin', false);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Название площадки')->required()->maxLength(200),
            TextInput::make('login')->label('Логин')->required()->maxLength(64)->helperText('Латинские буквы, цифры и подчёркивание')->regex(VideoPath::SITE_LOGIN)->unique(ignoreRecord: true),
            TextInput::make('password')->label('Пароль')->password()->revealable()->minLength(8)->maxLength(72)->required(fn (string $operation): bool => $operation === 'create')->dehydrated(fn (?string $state): bool => filled($state))->afterStateHydrated(fn (TextInput $component) => $component->state(null)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Площадка')->searchable()->sortable(),
            TextColumn::make('login')->label('Логин')->searchable()->sortable(),
            TextColumn::make('tours_count')->label('Туры')->counts('tours'),
            TextColumn::make('active')->label('Доступ')->badge()->formatStateUsing(fn (bool $state): string => $state ? 'Открыт' : 'Закрыт')->color(fn (bool $state): string => $state ? 'success' : 'gray'),
        ])->recordActions([
            Action::make('link')->label('Ссылка для входа')->icon('heroicon-o-link')
                ->visible(fn (User $record): bool => $record->active)
                ->modalHeading('Вход под пользователем')->modalSubmitAction(false)->modalCancelActionLabel('Закрыть')
                ->fillForm(fn (User $record): array => ['url' => $record->loginUrl(auth()->user())])
                ->schema([TextInput::make('url')->label('Ссылка действует 2 часа')->readOnly()->extraInputAttributes(['onclick' => 'this.select()'])
                    ->suffixAction(Action::make('copy')->label('Скопировать')->icon('heroicon-o-clipboard-document')->alpineClickHandler("
                        const field = \$el.closest('.fi-input-wrp').querySelector('input');
                        field.focus();
                        field.select();
                        if (window.isSecureContext && window.navigator.clipboard) {
                            window.navigator.clipboard.writeText(field.value).catch(() => document.execCommand('copy'));
                        } else {
                            document.execCommand('copy');
                        }
                        \$tooltip('Скопировано', { theme: \$store.theme, timeout: 2000 });
                    "))]),
            EditAction::make()->label('Изменить'),
            Action::make('toggle')->label(fn (User $record): string => $record->active ? 'Отключить' : 'Включить')->color('gray')->requiresConfirmation()
                ->action(fn (User $record): bool => $record->forceFill(['active' => ! $record->active])->save()),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageUsers::route('/')];
    }
}
