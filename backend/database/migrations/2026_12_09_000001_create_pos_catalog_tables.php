<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-103 (Mimoo PDV, passo 2.1): catálogo e custos do app de vendas em feiras, espelhando o SQLite do
 * celular (repositório app-mimoo-vendas-fisicas, CONTEXTO §6). Só cria tabelas `pos_*` novas.
 *
 * Exceções às convenções do site, decididas pelo Zocca: o id é ULID (26 caracteres, gerado no celular,
 * que vende sem internet) e não UUID; as datas vêm do celular em UTC com milissegundos. As regras dos
 * CHECKs do SQLite ficam na validação do push (passo 2.2), porque o site não usa SQL específico de banco.
 * Códigos (`code`, `sku`) só são únicos entre os não apagados no celular: aqui ficam só com índice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_materials', function (Blueprint $table): void {
            $this->identity($table);
            $table->string('name', 100);
            $this->catalogTimestamps($table);
        });

        Schema::create('pos_filaments', function (Blueprint $table): void {
            $this->identity($table);
            $table->foreignUlid('material_id')->constrained('pos_materials')->restrictOnDelete();
            $table->string('brand', 100);
            $table->string('color', 100);
            $table->integer('price_per_kg_cents');
            $table->boolean('active')->default(true);
            $this->catalogTimestamps($table);
        });

        Schema::create('pos_components', function (Blueprint $table): void {
            $this->identity($table);
            $table->string('name', 100);
            $table->string('kind', 20);
            $table->bigInteger('unit_cost_micro');
            $this->catalogTimestamps($table);
        });

        Schema::create('pos_products', function (Blueprint $table): void {
            $this->identity($table);
            $table->string('code', 30)->index();
            $table->string('name', 150);
            $table->string('short_name', 22);
            $table->string('category', 60);
            $table->json('tags');
            $table->string('photo_path', 255)->nullable();
            $table->string('status', 20)->default('active');
            $table->integer('sort_order')->default(0);
            $table->text('note')->nullable();
            $this->catalogTimestamps($table);
        });

        Schema::create('pos_variants', function (Blueprint $table): void {
            $this->identity($table);
            $table->foreignUlid('product_id')->constrained('pos_products')->restrictOnDelete();
            $table->string('sku', 60)->index();
            $table->string('size', 1)->nullable();
            $table->string('color_label', 100)->nullable();
            $table->json('swatch');
            $table->foreignUlid('filament_id')->nullable()->constrained('pos_filaments')->restrictOnDelete();
            $table->bigInteger('weight_mg')->default(0);
            $table->bigInteger('print_seconds')->default(0);
            $table->integer('assembly_minutes')->default(0);
            $table->foreignUlid('packaging_id')->nullable()->constrained('pos_components')->restrictOnDelete();
            $table->string('barcode', 60)->nullable();
            $table->boolean('active')->default(true);
            $this->catalogTimestamps($table);
        });

        Schema::create('pos_variant_components', function (Blueprint $table): void {
            $this->identity($table);
            $table->foreignUlid('variant_id')->constrained('pos_variants')->restrictOnDelete();
            $table->foreignUlid('component_id')->constrained('pos_components')->restrictOnDelete();
            $table->integer('qty');
            $this->catalogTimestamps($table);

            $table->index(['variant_id', 'component_id']);
        });

        Schema::create('pos_cost_settings', function (Blueprint $table): void {
            $this->identity($table);
            $table->bigInteger('kwh_price_micro');
            $table->integer('printer_kwh_per_hour_milli');
            $table->integer('labor_per_hour_cents');
            $table->integer('default_margin_bp');
            $table->dateTime('valid_from', 3)->index();
            $this->catalogTimestamps($table);
        });

        Schema::create('pos_price_list', function (Blueprint $table): void {
            $this->identity($table);
            $table->foreignUlid('variant_id')->constrained('pos_variants')->restrictOnDelete();
            $table->integer('sale_price_cents');
            $table->dateTime('valid_from', 3);
            $table->dateTime('valid_to', 3)->nullable();
            $this->catalogTimestamps($table);

            $table->index(['variant_id', 'valid_from']);
        });

        Schema::create('pos_bundles', function (Blueprint $table): void {
            $this->identity($table);
            $table->string('name', 100);
            $table->integer('price_cents');
            $this->catalogTimestamps($table);
        });

        Schema::create('pos_bundle_items', function (Blueprint $table): void {
            $this->identity($table);
            $table->foreignUlid('bundle_id')->constrained('pos_bundles')->restrictOnDelete();
            $table->foreignUlid('variant_id')->constrained('pos_variants')->restrictOnDelete();
            $table->integer('qty');
            $this->catalogTimestamps($table);

            $table->index(['bundle_id', 'variant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_bundle_items');
        Schema::dropIfExists('pos_bundles');
        Schema::dropIfExists('pos_price_list');
        Schema::dropIfExists('pos_cost_settings');
        Schema::dropIfExists('pos_variant_components');
        Schema::dropIfExists('pos_variants');
        Schema::dropIfExists('pos_products');
        Schema::dropIfExists('pos_components');
        Schema::dropIfExists('pos_filaments');
        Schema::dropIfExists('pos_materials');
    }

    /**
     * Id ULID vindo do celular e o aparelho que criou o registro (`device_id`, sem FK: o cadastro feito no
     * painel, no passo 2.4, ainda vai definir qual aparelho assina).
     */
    private function identity(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->ulid('device_id')->index();
    }

    /**
     * Datas do celular (UTC, milissegundos) e `server_updated_at`, a hora do servidor que o pull usa como
     * checkpoint (nunca o relógio do celular).
     */
    private function catalogTimestamps(Blueprint $table): void
    {
        $table->dateTime('created_at', 3);
        $table->dateTime('updated_at', 3);
        $table->dateTime('deleted_at', 3)->nullable();
        $table->dateTime('server_updated_at', 3)->nullable();

        $table->index(['server_updated_at', 'id']);
    }
};
