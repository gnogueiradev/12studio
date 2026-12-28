<?php

namespace App\Models;

use App\Concerns\HasTags;
use App\Concerns\HasTranslations;
use App\Observers\StripeCatalogObserver;
use App\Support\SearchText;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $category_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string $status
 * @property bool $featured
 * @property int $vat_rate
 * @property string $fulfillment_mode
 * @property int|null $production_time_days
 * @property bool $allow_backorder
 * @property int|null $max_open_production_qty
 * @property array<int, array<string, mixed>>|null $personalization_fields
 * @property int|null $personalization_surcharge_cents
 * @property int|null $market_price_cents
 * @property string|null $market_price_source
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property string|null $search_text
 * @property int $sort_order
 * @property string|null $stripe_product_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Category|null $category
 *
 * Agregados da listagem do backoffice. Nao sao colunas: so existem quando a
 * consulta os pede com withSum(), e vem a null num produto sem variantes.
 * @property-read int|null $ready_stock
 */
#[Fillable([
    'category_id', 'name', 'slug', 'description', 'status', 'featured',
    'vat_rate', 'fulfillment_mode', 'production_time_days', 'allow_backorder',
    'max_open_production_qty', 'personalization_fields',
    'personalization_surcharge_cents', 'seo_title', 'seo_description', 'sort_order',
    'market_price_cents', 'market_price_source',
])]
#[ObservedBy(StripeCatalogObserver::class)]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    use HasTags;

    /** @use HasTranslations<ProductTranslation> */
    use HasTranslations;

    /*
     * Apagar e sair de vista, nao desaparecer: a linha fica para as encomendas
     * e os movimentos de stock das variantes continuarem a ter dono. E o
     * unico modelo com SoftDeletes — os outros arquivam-se por estado, e este
     * tambem (ver ProductService::delete, que faz as duas coisas).
     *
     * Um estado `deleted` em STATUSES dava o mesmo sem coluna nova, mas tinha
     * de ser excluido a mao em cada consulta (listagem, contagens, categorias,
     * etiquetas, MCP) e ficava escolhivel no formulario. O scope global
     * esconde-o tambem das consultas que ainda ninguem escreveu.
     */
    use SoftDeletes;

    // Convencao qrcode: const arrays em vez de PHP enums.
    public const STATUSES = ['draft', 'active', 'archived'];

    public const FULFILLMENT_MODES = ['in_stock', 'made_to_order', 'custom'];

    /**
     * O texto de pesquisa da montra acompanha o nome e a descricao, seja qual
     * for o caminho da gravacao (backoffice, MCP, Etsy).
     */
    protected static function booted(): void
    {
        static::saving(function (Product $product): void {
            if ($product->isDirty(['name', 'description']) || $product->search_text === null) {
                $product->search_text = SearchText::normalize($product->name, $product->description);
            }
        });
    }

    /**
     * Os campos de personalizacao com chave em texto (o JSON vem da BD e um
     * item estragado nao pode rebentar a montra).
     *
     * @return array<int, array<string, mixed>>
     */
    public function personalizationFieldList(): array
    {
        /** @var array<int, mixed> $raw */
        $raw = (array) $this->personalization_fields;

        return array_values(array_filter(
            $raw,
            fn (mixed $field): bool => is_array($field) && is_string($field['key'] ?? null),
        ));
    }

    /**
     * @return array<int, string>
     */
    public static function translatableFields(): array
    {
        return ['name', 'description', 'seo_title', 'seo_description'];
    }

    /** @return HasMany<ProductTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(ProductTranslation::class);
    }

    public function tagScope(): string
    {
        return Tag::SCOPE_PRODUCT;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'featured' => 'boolean',
            'sort_order' => 'integer',
            'vat_rate' => 'integer',
            'production_time_days' => 'integer',
            'allow_backorder' => 'boolean',
            'max_open_production_qty' => 'integer',
            'personalization_fields' => 'array',
            'personalization_surcharge_cents' => 'integer',
            // Com IVA, como se le na montra de quem o vende. Null = sem
            // referencia: a calculadora fica so com as regras de custo.
            'market_price_cents' => 'integer',
        ];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return HasMany<Variant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(Variant::class);
    }

    /**
     * So os tamanhos das variantes, arquivadas incluidas: o que a
     * personalizacao por tamanho precisa (PersonalizationSchema). A parte de
     * `variants`, que na montra vem so com as que estao a venda.
     *
     * @return HasMany<Variant, $this>
     */
    public function sizeVariants(): HasMany
    {
        return $this->variants()->select(['id', 'product_id', 'size_label'])->whereNotNull('size_label');
    }

    /** @return HasMany<ProductImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    /** @return HasOne<ProductImage, $this> */
    public function primaryImage(): HasOne
    {
        return $this->hasOne(ProductImage::class)->where('is_primary', true);
    }

    /** @return HasOne<Variant, $this> */
    public function defaultVariant(): HasOne
    {
        return $this->hasOne(Variant::class)->where('is_default', true);
    }

    /**
     * O anuncio deste produto na Etsy, se tiver um (ou conteudo preparado
     * para um).
     *
     * @return HasOne<EtsyListing, $this>
     */
    public function etsyListing(): HasOne
    {
        return $this->hasOne(EtsyListing::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isMadeToOrder(): bool
    {
        return $this->fulfillment_mode === 'made_to_order';
    }

    /**
     * Personalizados sao isentos do direito de resolucao de 14 dias — a
     * pagina do produto mostra a nota de devolucao quando isto e true.
     */
    public function isCustom(): bool
    {
        return $this->fulfillment_mode === 'custom';
    }

    public function isPersonalizable(): bool
    {
        return ! empty($this->personalization_fields);
    }

    /**
     * A unica regra do que a montra publica mostra: ativo (o soft delete ja
     * tira os apagados), numa categoria que nao foi arquivada, e com pelo
     * menos uma variante a venda (Variant::scopeVisibleInStore).
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeVisibleInStore(Builder $query): Builder
    {
        return $query
            ->where('status', 'active')
            ->where(fn (Builder $query) => $query
                ->whereNull('category_id')
                ->orWhereHas('category', fn (Builder $category) => $category->whereIn('status', ['visible', 'hidden'])))
            ->whereHas('variants', fn (Builder $variant) => $variant->scopes('visibleInStore'));
    }
}
