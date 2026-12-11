<?php

declare(strict_types=1);

use App\Support\DatabaseSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-105 (Mimoo PDV, passo 2.2): o que o sync do celular precisa no servidor. Só mexe em tabelas `pos_*`
 * (criadas pela M-103, ainda sem deploy); nenhuma tabela da loja muda.
 *
 * - `pos_devices.token_hash`: SHA-256 (hex) do token do aparelho; o token em si nunca é gravado.
 * - `server_updated_by` no cadastro: aparelho que fez a última gravação aceita (null = painel). O push
 *   recusa como "conflict" o update de um aparelho quando outra origem mudou o registro depois da versão
 *   que ele conhecia (`base_server_updated_at`); a mudança do próprio aparelho não conflita com ele mesmo.
 * - `pos_pairing_codes`: código de uso único do QR de pareamento (só o hash, vale 15 min).
 * - `pos_divergences`: fato aceito do celular que contraria o servidor (saldo negativo, segunda feira
 *   aberta, venda em feira fechada), para o painel do passo 2.4. Só de inserção.
 */
return new class extends Migration
{
    /** Tabelas de cadastro (têm `server_updated_at`) que o push pode alterar. */
    private const CATALOG_TABLES = [
        'pos_materials', 'pos_filaments', 'pos_components', 'pos_products', 'pos_variants',
        'pos_variant_components', 'pos_cost_settings', 'pos_price_list', 'pos_bundles', 'pos_bundle_items',
        'pos_devices', 'pos_events', 'pos_stock_locations',
    ];

    public function up(): void
    {
        Schema::table('pos_devices', function (Blueprint $table): void {
            $table->char('token_hash', 64)->nullable()->unique();
        });

        foreach (self::CATALOG_TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->char('server_updated_by', 26)->nullable();
            });
        }

        Schema::create('pos_pairing_codes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('code_hash', 64)->unique();
            $table->dateTime('expires_at', 3);
            $table->dateTime('used_at', 3)->nullable();
            $table->ulid('device_id')->nullable();
            $table->dateTime('created_at', 3);
        });

        Schema::create('pos_divergences', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('device_id')->constrained('pos_devices')->restrictOnDelete();
            $table->string('kind', 40)->index();
            $table->string('entity', 40);
            $table->ulid('entity_id');
            $table->ulid('op_id');
            $table->json('detail')->nullable();
            $table->dateTime('created_at', 3);

            $table->index(['entity', 'entity_id']);
        });

        // Hash em hex só tem minúsculas, mas no MariaDB a comparação fica exata como nas outras colunas de token
        if (in_array(DB::getDriverName(), ['mariadb', 'mysql'], true)) {
            $prefix = DB::getTablePrefix();
            DB::statement(sprintf(
                'ALTER TABLE `%spos_devices` MODIFY `token_hash` CHAR(64) CHARACTER SET utf8mb4 COLLATE %s NULL',
                $prefix,
                DatabaseSettings::BINARY_COLLATION,
            ));
            DB::statement(sprintf(
                'ALTER TABLE `%spos_pairing_codes` MODIFY `code_hash` CHAR(64) CHARACTER SET utf8mb4 COLLATE %s NOT NULL',
                $prefix,
                DatabaseSettings::BINARY_COLLATION,
            ));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_divergences');
        Schema::dropIfExists('pos_pairing_codes');

        foreach (self::CATALOG_TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('server_updated_by');
            });
        }

        Schema::table('pos_devices', function (Blueprint $table): void {
            $table->dropUnique(['token_hash']);
            $table->dropColumn('token_hash');
        });
    }
};
