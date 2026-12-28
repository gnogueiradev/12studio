<?php

namespace App\Mcp\Tools\Write;

use App\Http\Requests\Product\UpdateProductRequest;
use App\Mcp\FormRequestRunner;
use App\Mcp\Presenters\CatalogPresenter;
use App\Mcp\Tools\WriteTool;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductService;
use App\Shop\Personalization\PersonalizationSchema;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('product_update')]
#[Title('Editar produto')]
#[Description('Altera os dados de um produto (não as variantes nem os preços — para isso usa variant_update). Só precisas de mandar os campos que mudam; o resto fica como está. Mandar "tags" substitui todas as etiquetas. Mudar o status para "active" põe o produto à venda. Mandar "personalization_fields" substitui TODOS os campos de personalização ([] tira-a; sem key, o mesmo rótulo mantém a chave e as traduções mantêm-se); "personalization_surcharge" sozinha muda só a sobretaxa dos campos que já existem.')]
#[IsDestructive(false)]
#[IsIdempotent]
class ProductUpdateTool extends WriteTool
{
    /** Campos do produto que esta ferramenta pode mudar. */
    private const FIELDS = [
        'name', 'slug', 'category_id', 'description', 'tags', 'status', 'featured',
        'vat_rate', 'fulfillment_mode', 'production_time_days', 'allow_backorder',
        'max_open_production_qty', 'market_price', 'market_price_source',
        'personalization_fields', 'personalization_surcharge',
    ];

    public function __construct(
        private FormRequestRunner $runner,
        private ProductService $products,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required()->description('Id do produto.'),
            'name' => $schema->string()->max(120),
            'slug' => $schema->string()->max(140)->description('Novo endereço. Cuidado: muda o link público do produto.'),
            'category_id' => $schema->integer()->description('Categoria (ver categories_list).'),
            'description' => $schema->string()->max(10000)->description('Descrição em HTML simples. É limpa antes de gravar.'),
            'tags' => $schema->array()->items($schema->string()->max(60))->max(20)->description('Substitui TODAS as etiquetas.'),
            'status' => $schema->string()->enum(Product::STATUSES),
            'featured' => $schema->boolean(),
            'vat_rate' => $schema->integer()->min(0)->max(100),
            'fulfillment_mode' => $schema->string()->enum(Product::FULFILLMENT_MODES),
            'production_time_days' => $schema->integer()->min(0)->max(60),
            'allow_backorder' => $schema->boolean(),
            'max_open_production_qty' => $schema->integer()->min(1)->max(65535),
            'market_price' => $schema->string()
                ->description('Preço de mercado COM IVA, ex. "22,90": o que um produto equivalente custa lá fora. Sobe o Recomendado e o Premium sugeridos, nunca o Mínimo, e avisa quando o Mínimo fica acima dele. "" tira a referência.'),
            'market_price_source' => $schema->string()->max(255)
                ->description('De onde veio o preço de mercado: um URL ou uma nota curta, ex. "LUME ALYQO 22,90". "" apaga.'),
            'personalization_fields' => $schema->array()->items($schema->object([
                'key' => $schema->string()->max(60)->description('Identificador do campo. Não mandes: nasce do rótulo e nunca muda.'),
                'label' => $schema->string()->min(1)->max(60)->required()->description('O que o cliente vê, ex. "Nome na peça".'),
                'type' => $schema->string()->enum(PersonalizationSchema::TYPES)->required()->description('text, number, choice (lista de opções) ou note (aviso sem resposta).'),
                'required' => $schema->boolean()->description('O cliente tem de preencher.'),
                'maxLength' => $schema->integer()->min(1)->max(200)->description('Máximo de caracteres (text: 40 por omissão; note: 200).'),
                'options' => $schema->array()->items($schema->object([
                    'value' => $schema->string()->min(1)->max(60)->required(),
                ]))->min(2)->max(20)->description('Só para choice: 2 a 20 opções.'),
                'sizes' => $schema->array()->items($schema->string()->max(60))->max(20)->description('O campo só aparece nestes tamanhos das variantes, ex. ["Conjunto de 3"]. Sem isto, fica como está (num campo novo, em todos); [] volta a mostrá-lo em todos.'),
            ]))->max(5)->description('Campos que o cliente preenche antes de comprar (até 5). Mandar a lista substitui-a TODA; [] tira a personalização. Um campo sem key com o mesmo rótulo de um gravado mantém a chave, e as traduções (campos e opções) mantêm-se.'),
            'personalization_surcharge' => $schema->string()
                ->description('Sobretaxa em euros COM IVA (0 a 50), ex. "3,50", somada ao preço quando o cliente preenche algum campo (as notas não contam). Só com pelo menos um campo que não seja note. "" tira-a.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $product = Product::query()->with('tags')->find((int) $request->get('id'));

        if ($product === null) {
            return Response::error('Produto não encontrado.');
        }

        $sent = Arr::only($request->all(), self::FIELDS);

        if ($sent === []) {
            return Response::error('Não indicaste nenhum campo para mudar.');
        }

        // O pedido do backoffice quer o produto inteiro: o que nao veio e o
        // que ja la esta. As etiquetas so entram se vierem (null = nao mexer),
        // e os campos de personalizacao tambem: um JSON antigo e estragado nao
        // pode travar a edicao de outra coisa (a sobretaxa sozinha valida-se
        // contra os gravados no proprio pedido).
        $current = [
            ...Arr::only($product->toArray(), array_diff(self::FIELDS, ['tags', 'personalization_fields', 'personalization_surcharge'])),
            'featured' => $product->featured,
            'allow_backorder' => $product->allow_backorder,
            // O pedido fala em euros; a coluna e em centimos.
            'market_price' => $product->market_price_cents === null ? null : Money::toDecimal($product->market_price_cents),
        ];

        $data = $this->runner->validate(UpdateProductRequest::class, [...$current, ...$sent], $user, ['product' => $product]);

        // So o que foi pedido segue para o servico — nunca reescrever campos
        // com os valores que acabaram de ser lidos (e a descricao nem passa
        // pelo purificador se nao mudou).
        $data = Arr::only($data, array_keys($sent));

        // O registo de alteracoes le as colunas: o preco de mercado e a
        // sobretaxa sao as de centimos.
        $columns = array_map(fn (string $key): string => match ($key) {
            'market_price' => 'market_price_cents',
            'personalization_surcharge' => 'personalization_surcharge_cents',
            default => $key,
        }, array_keys($data));

        // Mudar so os campos pode mexer na sobretaxa (fica, ou sai se ja nao
        // ha campo que a justifique): o registo tem de a mostrar.
        if (array_key_exists('personalization_fields', $data) && ! in_array('personalization_surcharge_cents', $columns, true)) {
            $columns[] = 'personalization_surcharge_cents';
        }

        $before = Arr::only($product->toArray(), $columns);
        $before['tags'] = $product->tags->pluck('name')->all();

        $this->products->update($product, $data);
        $product->refresh()->load(['category', 'tags', 'images', 'variants.color', 'variants.material']);

        $after = Arr::only($product->toArray(), $columns);
        $after['tags'] = $product->tags->pluck('name')->all();

        $this->changes = ['product_id' => $product->id, 'before' => $before, 'after' => $after];

        return Response::structured([
            'message' => 'Produto atualizado.',
            'changed' => array_keys($data),
            'product' => CatalogPresenter::productDetail($product),
        ]);
    }
}
