<?php

namespace App\Email\Templates;

use App\Email\EmailFamily;
use App\Email\Locale\MailLocale;
use App\Services\BrandSettings;
use InvalidArgumentException;

/**
 * O que se pode editar em cada email. O texto por omissao reproduz byte a
 * byte o de hoje: sem gravacoes, nada muda. Vive no codigo (e nao na BD) para
 * que uma correcao aqui chegue a quem nunca gravou o campo, ou o repos.
 */
final class TemplateCatalog
{
    /**
     * @return array<string, TemplateDefinition>
     */
    public static function all(): array
    {
        $brand = app(BrandSettings::class)->name();
        $order = [
            'encomenda' => self::variable('Número da encomenda', '2026-0042'),
            'total' => self::variable('Total da encomenda', '42,50 €'),
            'marca' => self::variable('Nome da loja', '12studio', $brand),
        ];
        $customer = ['nome' => self::variable('Nome do cliente', 'Ana Silva', 'cliente')];
        // Sem nome: o RepeatOffersTest confere que o nome nao vai na oferta.
        $offer = [
            'encomenda' => $order['encomenda'],
            'codigo' => self::variable('Código de desconto', 'VOLTA-ABCD1234'),
            'valor' => self::variable('Desconto', '10 %'),
            'validade' => self::variable('Válido até', '16/12/2026'),
            'marca' => $order['marca'],
        ];

        $definitions = [
            new TemplateDefinition(
                key: 'order_confirmation',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Encomenda registada',
                fields: [
                    ['name' => 'subject', 'label' => 'Assunto', 'kind' => TemplateDefinition::KIND_LINE],
                    ['name' => 'subject_multibanco', 'label' => 'Assunto (por pagar no Multibanco)', 'kind' => TemplateDefinition::KIND_LINE],
                    ['name' => 'intro', 'label' => 'Introdução', 'kind' => TemplateDefinition::KIND_TEXT],
                    ['name' => 'outro', 'label' => 'Fecho', 'kind' => TemplateDefinition::KIND_TEXT],
                ],
                // Sem nome: numa compra sem conta e o que quem comprou
                // escreveu, e o email pode nao ser o dele (reverificacao de
                // 2026-11-28). O painel Multibanco fica fixo no Blade.
                variables: $order,
                defaults: [
                    'subject' => 'Encomenda {{encomenda}} confirmada',
                    'subject_multibanco' => 'Encomenda {{encomenda}}: falta o pagamento',
                    'intro' => 'Olá, registámos a encomenda **{{encomenda}}**.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'order_payment_received',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Pagamento recebido',
                fields: self::layeredFields(),
                variables: $customer + $order,
                defaults: [
                    'subject' => 'Pagamento recebido: encomenda {{encomenda}}',
                    'intro' => "Olá {{nome}}, o pagamento da encomenda **{{encomenda}}** ({{total}}) chegou.\n\nJá estamos a preparar tudo. Avisamos-te quando a encomenda seguir.",
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'order_shipped',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Encomenda enviada',
                fields: self::layeredFields(),
                variables: $customer + $order,
                defaults: [
                    'subject' => 'A tua encomenda {{encomenda}} seguiu viagem',
                    'intro' => 'Olá {{nome}}, a encomenda **{{encomenda}}** já saiu daqui.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            // O link para descarregar o PDF da fatura, carregado no backoffice.
            new TemplateDefinition(
                key: 'invoice_available',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Fatura disponível',
                fields: self::layeredFields(),
                variables: $customer + $order,
                defaults: [
                    'subject' => 'A fatura da encomenda {{encomenda}}',
                    'intro' => 'Olá {{nome}}, a fatura da encomenda **{{encomenda}}** já está pronta.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            // Os avisos das automacoes dos eventos da encomenda, com o nome
            // como no pagamento recebido. Sem promocao nenhuma.
            new TemplateDefinition(
                key: 'order_in_production',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Encomenda em produção',
                fields: self::layeredFields(),
                variables: $customer + $order,
                defaults: [
                    'subject' => 'A encomenda {{encomenda}} já está a ser feita',
                    'intro' => 'Olá {{nome}}, começámos a fazer a encomenda **{{encomenda}}**. Avisamos-te quando seguir.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'order_cancelled',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Encomenda cancelada',
                fields: self::layeredFields(),
                variables: $customer + $order,
                defaults: [
                    'subject' => 'A encomenda {{encomenda}} foi cancelada',
                    'intro' => "Olá {{nome}}, a encomenda **{{encomenda}}** foi cancelada.\n\nSe não pediste o cancelamento ou tens alguma dúvida, responde a este email.",
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'order_refunded',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Encomenda reembolsada',
                fields: self::layeredFields(),
                variables: $customer + $order,
                defaults: [
                    'subject' => 'Reembolso da encomenda {{encomenda}}',
                    'intro' => 'Olá {{nome}}, fizemos o reembolso da encomenda **{{encomenda}}** ({{total}}). Conforme o meio de pagamento, pode demorar uns dias a aparecer na tua conta.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            // Sem nome, como a confirmacao. O painel Multibanco, o botao do
            // talao e o aviso do cancelamento ficam fixos no Blade.
            new TemplateDefinition(
                key: 'multibanco_expiring',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Referência Multibanco a expirar',
                fields: self::layeredFields(),
                variables: [
                    'encomenda' => $order['encomenda'],
                    'total' => $order['total'],
                    'validade' => self::variable('Pagar até', '2 de dezembro de 2026, 10:49'),
                    'marca' => $order['marca'],
                ],
                defaults: [
                    'subject' => 'Encomenda {{encomenda}}: a referência Multibanco expira em breve',
                    'intro' => 'Olá, a referência Multibanco da encomenda **{{encomenda}}** expira a {{validade}}. Se ainda quiseres a encomenda, paga até lá com estes dados:',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            // Sem nome (foi escrito por quem comprou). A lista dos itens, o
            // botao para voltar ao carrinho e a saida da familia (`customer`
            // ou `marketing`, a da corrida) ficam fixos no Blade.
            new TemplateDefinition(
                key: 'abandoned_payment',
                family: EmailFamily::CUSTOMER,
                label: 'Pagamento abandonado',
                fields: self::layeredFields(),
                variables: ['marca' => $order['marca']],
                defaults: [
                    'subject' => 'Ficou uma compra a meio na {{marca}}',
                    'intro' => 'Começaste uma compra na {{marca}} e o pagamento não chegou ao fim. Guardámos o que escolheste:',
                    'outro' => "Se tiveres alguma dúvida, responde a este email.\n\nObrigado,\n{{marca}}",
                ],
            ),
            // O nome e o da conta (o carrinho e de um cliente com sessao). A
            // lista dos itens, o botao para retomar o carrinho e a saida da
            // familia (a da corrida) ficam fixos no Blade.
            new TemplateDefinition(
                key: 'abandoned_cart',
                family: EmailFamily::CUSTOMER,
                label: 'Carrinho abandonado',
                fields: self::layeredFields(),
                variables: $customer + ['marca' => $order['marca']],
                defaults: [
                    'subject' => 'Deixaste peças no carrinho da {{marca}}',
                    'intro' => 'Olá {{nome}}, guardámos o teu carrinho. Quando quiseres, é só voltar:',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            // As pecas que o cliente viu (imagem, nome, preco), o botao para a
            // loja e a saida da familia ficam fixos no Blade. Sem desconto.
            new TemplateDefinition(
                key: 'browse_abandonment',
                family: EmailFamily::CUSTOMER,
                label: 'Viu e não comprou',
                fields: self::layeredFields(),
                variables: $customer + ['marca' => $order['marca']],
                defaults: [
                    'subject' => 'Ainda a pensar nisto?',
                    'intro' => 'Olá {{nome}}, vimos que estiveste a ver estas peças. Ficam aqui para quando quiseres voltar.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            // Depois do envio. O nome e o da conta (o cliente da base). A
            // saida das ofertas fica fixa no Blade; na opiniao, tambem o botao
            // (so com o link gravado na automacao) ou a linha de recurso.
            new TemplateDefinition(
                key: 'care_tips',
                family: EmailFamily::CUSTOMER,
                label: 'Cuidados com a peça',
                fields: self::layeredFields(),
                variables: $customer + ['encomenda' => $order['encomenda'], 'marca' => $order['marca']],
                defaults: [
                    'subject' => 'Como cuidar da tua peça da {{marca}}',
                    'intro' => "Olá {{nome}}, a encomenda **{{encomenda}}** já deve ter chegado. Ficam aqui uns cuidados para a peça durar muitos anos:\n\n– Longe do sol direto e de fontes de calor, como radiadores ou um carro ao sol: o plástico pode deformar.\n– Para limpar, chega um pano macio e ligeiramente húmido. Evita álcool e produtos agressivos.\n– Se a peça tiver partes que encaixam, encaixa e desencaixa com calma.",
                    'outro' => "Qualquer dúvida, responde a este email.\n\nObrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'review_request',
                family: EmailFamily::CUSTOMER,
                label: 'Pedido de opinião',
                fields: self::layeredFields(),
                variables: $customer + ['encomenda' => $order['encomenda'], 'marca' => $order['marca']],
                defaults: [
                    'subject' => 'O que achaste da encomenda {{encomenda}}?',
                    'intro' => 'Olá {{nome}}, já passaram uns dias desde que a encomenda **{{encomenda}}** chegou. Gostávamos muito de saber o que achaste: a tua opinião ajuda-nos a melhorar e ajuda outras pessoas a escolher.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            // O botao para a loja e a saida das ofertas ficam fixos no Blade.
            // Sem desconto.
            new TemplateDefinition(
                key: 'win_back',
                family: EmailFamily::CUSTOMER,
                label: 'Saudades',
                fields: self::layeredFields(),
                variables: $customer + ['marca' => $order['marca']],
                defaults: [
                    'subject' => 'Há novidades na {{marca}}',
                    'intro' => 'Olá {{nome}}, já há algum tempo que não passas pela {{marca}}. Entretanto chegaram peças novas à loja.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            // O aniversario da 1.ª compra: o botao e a saida ficam fixos.
            // `{{anos}}` e "um ano" ou "N anos" na lingua do email. Sem desconto.
            new TemplateDefinition(
                key: 'first_order_anniversary',
                family: EmailFamily::CUSTOMER,
                label: 'Aniversário da primeira compra',
                fields: self::layeredFields(),
                variables: $customer + [
                    'anos' => self::variable('Tempo desde a primeira compra', 'um ano'),
                    'marca' => $order['marca'],
                ],
                defaults: [
                    'subject' => 'Faz hoje {{anos}} que fizeste a tua primeira encomenda',
                    'intro' => 'Olá {{nome}}, foi há {{anos}} que escolheste a {{marca}} pela primeira vez. Obrigado por continuares por aqui.',
                    'outro' => 'Vê o que há de novo na loja.',
                ],
            ),
            // O botao para a pagina do produto e a linha do rodape ficam
            // fixos no Blade. Sem nome: o email foi escrito na montra.
            new TemplateDefinition(
                key: 'back_in_stock',
                family: EmailFamily::REQUEST,
                label: 'Voltou ao stock',
                fields: self::layeredFields(),
                variables: [
                    'produto' => self::variable('Produto', 'Vaso Geométrico (Grande)'),
                    'marca' => $order['marca'],
                ],
                defaults: [
                    'subject' => 'Voltou: {{produto}}',
                    'intro' => 'Pediste para te avisarmos: **{{produto}}** já está disponível na {{marca}}.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            // Nas ofertas e nas boas-vindas, o painel do codigo, as condicoes
            // (com a validade) e a recusa ficam fixos no Blade.
            new TemplateDefinition(
                key: 'repeat_offer',
                family: EmailFamily::CUSTOMER,
                label: 'Oferta para voltar a comprar',
                fields: self::layeredFields(),
                variables: $offer,
                defaults: [
                    'subject' => 'Obrigado pela tua compra: {{valor}} na próxima',
                    'intro' => 'Esperamos que estejas a gostar da encomenda **{{encomenda}}**. Para a próxima, tens este código:',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'repeat_offer_reminder',
                family: EmailFamily::CUSTOMER,
                label: 'Lembrete da oferta para voltar a comprar',
                fields: self::layeredFields(),
                variables: $offer,
                defaults: [
                    'subject' => 'O teu código de {{valor}} está quase a expirar',
                    'intro' => 'Depois da encomenda **{{encomenda}}**, deixámos-te este código para a próxima compra. Ainda vais a tempo:',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'welcome_promo_code',
                family: EmailFamily::REQUEST,
                label: 'Desconto de boas-vindas',
                fields: self::layeredFields(),
                // O nome da loja fica escrito, como hoje.
                variables: [
                    'codigo' => self::variable('Código de desconto', 'BEMVINDO-XY12'),
                    'valor' => self::variable('Desconto', '5,00 €'),
                    'validade' => self::variable('Válido até', '24/01/2027'),
                ],
                defaults: [
                    'subject' => 'Tens um desconto de boas-vindas na 12studio',
                    'intro' => 'Obrigado por teres criado conta. Para a primeira compra, tens este código:',
                    'outro' => "Obrigado,\n12studio",
                ],
            ),
            // Na newsletter, o botao de confirmar e o prazo do link ficam fixos.
            new TemplateDefinition(
                key: 'newsletter_confirmation',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Confirmar a inscrição na newsletter',
                fields: self::layeredFields(),
                variables: ['marca' => $order['marca']],
                defaults: [
                    'subject' => 'Confirma a tua inscrição na newsletter',
                    'intro' => 'Pediste para receber os emails da {{marca}}: o resumo mensal, novidades, promoções e lembretes. Em cada email podes escolher os temas ou sair. Carrega no botão para confirmares:',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'newsletter_invite',
                family: EmailFamily::REQUEST,
                label: 'Convite da lista "em breve"',
                fields: self::layeredFields(),
                variables: ['marca' => $order['marca']],
                defaults: [
                    'subject' => 'A loja abriu: queres receber as novidades?',
                    'intro' => "Deixaste-nos o teu email para saberes quando a {{marca}} abrisse. Já abriu!\n\nSe quiseres, também podes receber os emails da {{marca}}: o resumo mensal, novidades e promoções, e escolhes os temas quando quiseres. Carrega no botão para confirmares:",
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            // As boas-vindas da newsletter (marketing, tema `news`). Sem nome:
            // a inscricao so tem o email. O botao para a loja, as pecas do
            // passo 2 (so nome e link) e a saida com os temas ficam fixos no
            // Blade. Sem promessas: nem descontos nem quantos emails.
            new TemplateDefinition(
                key: 'newsletter_welcome_1',
                family: EmailFamily::MARKETING,
                label: 'A história da 12studio',
                fields: self::layeredFields(),
                variables: ['marca' => $order['marca']],
                defaults: [
                    'subject' => 'Obrigado por te juntares à {{marca}}',
                    'intro' => "Olá, obrigado por confirmares a inscrição.\n\nA {{marca}} faz peças em impressão 3D, impressas por nós, camada a camada. É por aqui que te vamos contando as novidades da loja.",
                    'outro' => "Se quiseres dizer olá, responde a este email.\n\nObrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'newsletter_welcome_2',
                family: EmailFamily::MARKETING,
                label: 'Os mais procurados',
                fields: self::layeredFields(),
                variables: ['marca' => $order['marca']],
                defaults: [
                    'subject' => 'Algumas peças da {{marca}}',
                    'intro' => 'Olá, ficam aqui algumas peças da {{marca}} para conheceres:',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
        ];

        $all = [];

        foreach ($definitions as $definition) {
            $all[$definition->key] = $definition;
        }

        return $all;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function get(string $key): TemplateDefinition
    {
        return self::all()[$key] ?? throw new InvalidArgumentException("Template desconhecido: {$key}");
    }

    /**
     * O texto por omissao de um campo numa lingua: em portugues, o deste
     * catalogo; nas outras, o `emails.templates.<key>.<campo>` dessa lingua
     * (sem cair no `fallback_locale` da app). Uma traducao em falta (ou
     * vazia) volta ao portugues, nunca a uma string vazia nem a chave.
     */
    public static function defaultText(TemplateDefinition $definition, string $field, string $locale): string
    {
        $portuguese = $definition->defaults[$field] ?? '';

        if (MailLocale::isDefault($locale)) {
            return $portuguese;
        }

        $key = "emails.templates.{$definition->key}.{$field}";
        $translator = app('translator');

        if (! $translator->has($key, $locale, false)) {
            return $portuguese;
        }

        $text = $translator->get($key, [], $locale, false);

        return is_string($text) && trim($text) !== '' ? $text : $portuguese;
    }

    /**
     * Os recursos das variaveis numa lingua (`{{nome}}` vazio): em portugues,
     * os deste catalogo; nas outras, o `emails.variables.<nome>.fallback`
     * dessa lingua, quando existe (sem cair no `fallback_locale` da app). Um
     * recurso que nao se traduz (o nome da loja) fica como esta.
     *
     * @return array<string, string>
     */
    public static function fallbacks(TemplateDefinition $definition, string $locale): array
    {
        $fallbacks = $definition->fallbacks();

        if (MailLocale::isDefault($locale)) {
            return $fallbacks;
        }

        $translator = app('translator');

        foreach (array_keys($fallbacks) as $name) {
            $key = "emails.variables.{$name}.fallback";

            if (! $translator->has($key, $locale, false)) {
                continue;
            }

            $text = $translator->get($key, [], $locale, false);

            if (is_string($text) && trim($text) !== '') {
                $fallbacks[$name] = $text;
            }
        }

        return $fallbacks;
    }

    /**
     * O assunto, a introducao e o fecho dos transacionais por camadas.
     *
     * @return list<array{name: string, label: string, kind: 'line'|'text'}>
     */
    private static function layeredFields(): array
    {
        return [
            ['name' => 'subject', 'label' => 'Assunto', 'kind' => TemplateDefinition::KIND_LINE],
            ['name' => 'intro', 'label' => 'Introdução', 'kind' => TemplateDefinition::KIND_TEXT],
            ['name' => 'outro', 'label' => 'Fecho', 'kind' => TemplateDefinition::KIND_TEXT],
        ];
    }

    /**
     * @return array{label: string, example: string, fallback: string}
     */
    private static function variable(string $label, string $example, string $fallback = ''): array
    {
        return ['label' => $label, 'example' => $example, 'fallback' => $fallback];
    }
}
