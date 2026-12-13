<?php

namespace App\Filament\Resources\AllowedHosts;

use App\Filament\Resources\AllowedHosts\Pages\CreateAllowedHost;
use App\Filament\Resources\AllowedHosts\Pages\EditAllowedHost;
use App\Filament\Resources\AllowedHosts\Pages\ListAllowedHosts;
use App\Models\AllowedHost;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Host whitelist used by TargetScope. Hosts are disabled rather than deleted,
 * the same as the old workspace page.
 */
class AllowedHostResource extends Resource
{
    protected static ?string $model = AllowedHost::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $navigationLabel = 'Whitelist host';

    protected static ?string $modelLabel = 'host';

    protected static ?string $pluralModelLabel = 'whitelist host';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('host')
                ->label('Host')
                ->helperText('Nama host atau alamat IP saja, misalnya app.example.test atau 127.0.0.1.')
                ->required()
                ->maxLength(253)
                ->rules([
                    fn (?AllowedHost $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $host = AllowedHost::normalize((string) $value);

                        if (! AllowedHost::isValidHost($host)) {
                            $fail('Masukkan nama host atau alamat IP tanpa skema, path, port, atau wildcard.');

                            return;
                        }

                        $taken = AllowedHost::query()
                            ->where('host', $host)
                            ->when($record !== null, fn ($query) => $query->whereKeyNot($record->getKey()))
                            ->exists();

                        if ($taken) {
                            $fail('Host ini sudah terdaftar.');
                        }
                    },
                ]),
            Toggle::make('is_active')->label('Aktif')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('host')->label('Host')->searchable()->sortable(),
                ToggleColumn::make('is_active')->label('Aktif'),
                TextColumn::make('updated_at')->label('Diubah')->since()->sortable(),
            ])
            ->defaultSort('host')
            ->recordActions([EditAction::make()]);
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('users.manage') ?? false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAllowedHosts::route('/'),
            'create' => CreateAllowedHost::route('/create'),
            'edit' => EditAllowedHost::route('/{record}/edit'),
        ];
    }
}
