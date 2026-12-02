<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Product extends Model
{
    use HasFactory, HasVersion4Uuids;

    protected $fillable = [
        'title',
        'slug',
        'description',
        'base_price_cents',
        'weight_grams',
        'estimated_print_time_hours',
        'allowed_materials',
        'is_active',
        'spec_technology',
        'spec_layer_height',
        'spec_infill',
        'spec_extra',
        'care_instructions',
    ];

    /**
     * M-101: textos que o formulário do painel já traz preenchidos num produto novo (os mesmos que eram
     * fixos para todos até a M-101). A migration dos produtos antigos tem os seus próprios literais.
     */
    public const DEFAULT_SPEC_TECHNOLOGY = 'FDM (Modelagem por Fusão e Deposição)';

    public const DEFAULT_SPEC_LAYER_HEIGHT = '0.12mm (Ultra Definição)';

    public const DEFAULT_SPEC_INFILL = '20% Padrão Gyroid Resistente';

    public const DEFAULT_CARE_INSTRUCTIONS = "Peça impressa em 3D: resistente e durável.\n"
        ."Evite expor a temperaturas acima de 55°C (como água fervente ou painel do carro ao sol).\n"
        .'Para limpeza, utilize pano levemente umedecido ou água corrente fria com sabão neutro.';

    /** Itens livres da ficha técnica: quantidade e tamanhos máximos. */
    public const SPEC_EXTRA_MAX_ITEMS = 6;

    public const SPEC_EXTRA_LABEL_MAX = 30;

    public const SPEC_EXTRA_VALUE_MAX = 60;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'base_price_cents' => 'integer',
            'weight_grams' => 'integer',
            'estimated_print_time_hours' => 'decimal:2',
            'allowed_materials' => 'array',
            'is_active' => 'boolean',
            'spec_extra' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Product $product): void {
            if (empty($product->slug)) {
                $baseSlug = Str::slug($product->title);
                $slug = $baseSlug;
                $count = 1;
                while (static::where('slug', $slug)->exists()) {
                    $slug = "{$baseSlug}-{$count}";
                    $count++;
                }
                $product->slug = $slug;
            }
        });
    }

    /**
     * Códigos de "Materiais Homologados" em minúsculas (peça sem a lista vale PLA, como no checkout).
     *
     * @return array<int, string>
     */
    public static function normalizeMaterialCodes(mixed $allowedMaterials): array
    {
        $codes = is_array($allowedMaterials) ? $allowedMaterials : ['pla'];

        return array_values(array_map(
            fn (mixed $code): string => $code instanceof \BackedEnum ? (string) $code->value : strtolower(trim((string) $code)),
            $codes
        ));
    }

    /**
     * Itens livres da ficha (M-101) na ordem do painel, só os com nome e valor preenchidos.
     *
     * @return list<array{label: string, value: string}>
     */
    public function specExtraItems(): array
    {
        $items = [];
        foreach (is_array($this->spec_extra) ? $this->spec_extra : [] as $item) {
            $label = is_array($item) ? trim((string) ($item['label'] ?? '')) : '';
            $value = is_array($item) ? trim((string) ($item['value'] ?? '')) : '';

            if ($label !== '' && $value !== '') {
                $items[] = ['label' => $label, 'value' => $value];
            }
        }

        return $items;
    }

    /**
     * Frases de "Cuidados com a Peça" (M-101): uma por linha, sem as linhas vazias.
     *
     * @return list<string>
     */
    public function careInstructionLines(): array
    {
        $lines = preg_split('/\R/u', (string) $this->care_instructions) ?: [];

        return array_values(array_filter(array_map('trim', $lines), fn (string $line): bool => $line !== ''));
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('display_order');
    }

    public function primaryImage(): HasOne
    {
        return $this->hasOne(ProductImage::class)->orderBy('display_order');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'category_product')->withTimestamps();
    }

    public function colors(): BelongsToMany
    {
        return $this->belongsToMany(Color::class)->withTimestamps();
    }

    public function sizes(): BelongsToMany
    {
        return $this->belongsToMany(Size::class)->withTimestamps();
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
