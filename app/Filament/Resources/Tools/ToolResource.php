<?php

namespace App\Filament\Resources\Tools;

use App\Filament\Resources\Tools\Pages\ListTools;
use App\Models\Tool;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Tool catalog. Rows mirror the classes registered in config/llm.php, so the
 * admin can only switch a tool on or off, never create or delete one.
 */
class ToolResource extends Resource
{
    protected static ?string $model = Tool::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?string $navigationLabel = 'Katalog tool';

    protected static ?string $modelLabel = 'tool';

    protected static ?string $pluralModelLabel = 'katalog tool';

    protected static ?int $navigationSort = 1;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nama')->label('Nama')->searchable()->sortable(),
                TextColumn::make('deskripsi')->label('Deskripsi')->limit(80)->wrap(),
                TextColumn::make('tool_calls_count')->label('Dipakai')->counts('toolCalls')->sortable(),
                ToggleColumn::make('status')->label('Aktif'),
            ])
            ->defaultSort('nama');
    }

    public static function canCreate(): bool
    {
        return false;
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
        return ['index' => ListTools::route('/')];
    }
}
