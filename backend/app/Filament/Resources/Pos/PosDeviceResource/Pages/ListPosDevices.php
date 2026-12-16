<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosDeviceResource\Pages;

use App\Filament\Resources\Pos\PosDeviceResource;
use App\Services\Pos\PosDeviceTokens;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\HtmlString;

/**
 * M-106: "Gerar convite" (só admin). O código aparece uma única vez, num modal; não vai para log, para
 * notificação do Filament nem para o banco (lá fica só o SHA-256). Fechou o modal, só gerando outro.
 */
class ListPosDevices extends ListRecords
{
    protected static string $resource = PosDeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('invite')
                ->label('Gerar convite')
                ->icon('heroicon-o-qr-code')
                ->visible(fn (): bool => (bool) auth()->user()?->is_admin)
                ->requiresConfirmation()
                ->modalHeading('Conectar um celular')
                ->modalDescription('Gera um código de uso único que vale 15 minutos. Ele aparece uma vez só.')
                ->modalSubmitActionLabel('Gerar')
                ->action(function (): void {
                    abort_unless((bool) auth()->user()?->is_admin, 403);
                    $pairing = app(PosDeviceTokens::class)->createPairingCode();
                    $this->replaceMountedAction('showInvite', [
                        'text' => self::inviteText($pairing['code']),
                    ]);
                }),
        ];
    }

    /** Modal do convite, aberto só pelo "Gerar convite" (não aparece como botão). */
    public function showInviteAction(): Action
    {
        return Action::make('showInvite')
            ->visible(fn (): bool => (bool) auth()->user()?->is_admin)
            ->modalHeading('Convite gerado')
            ->modalContent(fn (array $arguments): HtmlString => new HtmlString(
                '<p class="text-sm">No celular: <strong>Mais → Sincronizar com o site → Conectar</strong>, e cole o texto abaixo. Vale 15 minutos e só uma vez.</p>'
                .'<textarea readonly rows="4" class="mt-3 w-full rounded-lg border-gray-300 font-mono text-sm dark:bg-gray-900" onclick="this.select()">'
                .e((string) ($arguments['text'] ?? '')).'</textarea>'
            ))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fechar');
    }

    /** Mesmo texto do QR do `mimoo:pdv-convite` (o app ignora o `api` e usa o endereço do build). */
    public static function inviteText(string $code): string
    {
        return json_encode([
            'v' => 1,
            'api' => rtrim((string) config('app.url'), '/').'/api/pos',
            'code' => $code,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
