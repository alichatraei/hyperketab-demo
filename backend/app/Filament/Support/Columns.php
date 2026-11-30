<?php

namespace App\Filament\Support;

use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;

/** Ready-made Persian table columns / infolist entries (toman, Jalali dates). */
final class Columns
{
    public static function toman(string $name, string $label): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->formatStateUsing(fn ($state): string => Fa::toman($state))
            ->placeholder('—')
            ->alignEnd()
            ->sortable();
    }

    public static function dateTime(string $name, string $label): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->formatStateUsing(fn ($state): string => Fa::dateTime($state))
            ->placeholder('—')
            ->sortable();
    }

    public static function tomanEntry(string $name, string $label): TextEntry
    {
        return TextEntry::make($name)
            ->label($label)
            ->formatStateUsing(fn ($state): string => Fa::toman($state))
            ->placeholder('—');
    }

    public static function dateTimeEntry(string $name, string $label): TextEntry
    {
        return TextEntry::make($name)
            ->label($label)
            ->formatStateUsing(fn ($state): string => Fa::dateTime($state))
            ->placeholder('—');
    }
}
