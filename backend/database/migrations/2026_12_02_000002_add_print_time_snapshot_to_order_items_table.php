<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-97: tempo de impressão (horas por unidade) do produto no momento da compra. O e-mail de confirmação soma
 * tempo × quantidade; pedido antigo (null) não mostra o tempo. Regra 9: snapshot, não recalcula de Product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->decimal('print_time_hours_snapshot', 5, 2)
                ->nullable()
                ->after('material_name_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('print_time_hours_snapshot');
        });
    }
};
