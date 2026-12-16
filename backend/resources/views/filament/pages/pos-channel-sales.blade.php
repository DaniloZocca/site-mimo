@php($rows = $this->getRows())
<x-filament-panels::page>
    <x-filament::section>
        {{ $this->form }}
    </x-filament::section>

    <x-filament::section>
        <x-slot name="description">
            Site: pedidos pagos (fila de impressão em diante), só as peças, sem frete, já com o desconto do Pix.
            PDV: vendas não estornadas. Dias no horário de São Paulo.
        </x-slot>

        <table class="w-full text-sm">
            <thead>
                <tr class="border-b text-left">
                    <th class="py-2">Canal</th>
                    <th class="py-2 text-right">Vendas</th>
                    <th class="py-2 text-right">Peças</th>
                    <th class="py-2 text-right">Faturamento</th>
                    <th class="py-2 text-right">Ticket médio</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr class="border-b" wire:key="{{ $row['channel'] }}">
                        <td class="py-2">{{ $row['label'] }}</td>
                        <td class="py-2 text-right tabular-nums">{{ $row['orders'] }}</td>
                        <td class="py-2 text-right tabular-nums">{{ $row['pieces'] }}</td>
                        <td class="py-2 text-right tabular-nums">R$ {{ \App\Support\MoneyInput::format($row['revenue_cents']) }}</td>
                        <td class="py-2 text-right tabular-nums">R$ {{ \App\Support\MoneyInput::format($row['average_ticket_cents']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-4 text-center">Escolha um período válido.</td></tr>
                @endforelse
            </tbody>
            @if ($rows !== [])
                <tfoot>
                    <tr class="font-bold">
                        <td class="py-2">Total</td>
                        <td class="py-2 text-right tabular-nums">{{ array_sum(array_column($rows, 'orders')) }}</td>
                        <td class="py-2 text-right tabular-nums">{{ array_sum(array_column($rows, 'pieces')) }}</td>
                        <td class="py-2 text-right tabular-nums">R$ {{ \App\Support\MoneyInput::format(array_sum(array_column($rows, 'revenue_cents'))) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </x-filament::section>
</x-filament-panels::page>
