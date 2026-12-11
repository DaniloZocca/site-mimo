<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Filament\Resources\Pos\PosDeviceResource\Pages;
use App\Models\Pos\PosDevice;
use App\Services\Pos\PosPanel;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: celulares do Mimoo PDV. "Gerar convite" (na lista) troca o `php artisan mimoo:pdv-convite`;
 * "Bloquear" troca o `mimoo:pdv-revogar`. O aparelho fixo do painel não aparece aqui.
 */
class PosDeviceResource extends Resource
{
    protected static ?string $model = PosDevice::class;

    protected static ?string $navigationIcon = 'heroicon-o-device-phone-mobile';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $modelLabel = 'Aparelho';

    protected static ?string $pluralModelLabel = 'Aparelhos';

    protected static ?int $navigationSort = 20;

    public const ROLES = ['owner' => 'Dono', 'helper' => 'Ajudante'];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereKeyNot(PosPanel::PANEL_DEVICE_ID)->whereNull('deleted_at'))
            ->columns([
                Tables\Columns\TextColumn::make('letter')->label('Letra')->weight('bold'),
                Tables\Columns\TextColumn::make('name')->label('Nome'),
                Tables\Columns\TextColumn::make('role')->label('Papel')
                    ->formatStateUsing(fn (string $state): string => self::ROLES[$state] ?? $state),
                Tables\Columns\TextColumn::make('last_seen_at')->label('Último sync')->dateTime('d/m/Y H:i', 'America/Sao_Paulo')->placeholder('Nunca'),
                Tables\Columns\TextColumn::make('app_version')->label('Versão do app')->placeholder('—'),
                Tables\Columns\TextColumn::make('revoked_at')->label('Situação')->badge()
                    ->state(fn (PosDevice $record): string => $record->revoked_at === null ? 'Ativo' : 'Bloqueado')
                    ->color(fn (string $state): string => $state === 'Ativo' ? 'success' : 'danger'),
            ])
            ->defaultSort('letter')
            ->actions([
                Tables\Actions\Action::make('revoke')
                    ->label('Bloquear')
                    ->color('danger')
                    ->icon('heroicon-o-no-symbol')
                    ->requiresConfirmation()
                    ->modalDescription('O celular para de sincronizar na hora (o que já está nele continua lá). Para voltar, gere um convite e conecte de novo.')
                    ->visible(fn (PosDevice $record): bool => $record->revoked_at === null && ! PosPanel::isPanel((string) $record->getKey()))
                    ->action(function (PosDevice $record): void {
                        if (app(PosPanel::class)->revoke($record)) {
                            Notification::make()->success()->title("Aparelho {$record->letter} bloqueado.")->send();
                        }
                    }),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPosDevices::route('/'),
        ];
    }
}
