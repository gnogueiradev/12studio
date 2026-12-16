<?php

/*
|--------------------------------------------------------------------------
| Textos dos emails
|--------------------------------------------------------------------------
|
| A moldura dos emails para clientes (titulos, tabelas, botoes, paineis,
| rodapes de saida, assuntos fixos), exatamente como sempre foi: os
| instantaneos de tests/Fixtures/mail comparam-na byte a byte. As vistas
| escrevem-na com `{!! __('emails.…') !!}` (e o que vem de fora passa por
| `e()`), por isso nada daqui leva HTML. Os emails para a equipa ficam em
| portugues e fora daqui.
|
| `variables.<nome>.fallback`: o recurso de uma variavel vazia, que em
| portugues e o do App\Email\Templates\TemplateCatalog (o teste confere).
|
| Os textos por omissao dos templates em portugues vivem no
| App\Email\Templates\TemplateCatalog (byte a byte os de hoje); por isso
| `templates` fica vazio aqui. As outras linguas traduzem-nos em
| `lang/{es,en,fr}/emails.php`, com as mesmas variaveis `{{...}}`.
|
*/

return [
    'variables' => [
        'nome' => ['fallback' => 'cliente'],
    ],

    'common' => [
        'thanks' => 'Com carinho,',
        'tagline' => 'Designed with purpose.',
        'view_shop' => 'Ver a loja',
        'back_to_cart' => 'Voltar ao carrinho',
        'cart_prices_note' => 'Os preços e o stock são os de hoje: confirmas tudo antes de pagar.',
        'order_number' => 'Encomenda: **:number**',
        'view_reference' => 'Ver a referência',
    ],

    'orders' => [
        'confirmation' => [
            'title' => 'Obrigado pela tua encomenda',
            'item' => 'Artigo',
            'qty' => 'Qt.',
            'line_total' => 'Total',
            'gift' => 'Oferta',
            'discount' => 'Desconto (:code): −:amount',
            'shipping' => 'Portes: :amount',
            'total' => '**Total: :amount**',
            'multibanco_title' => 'Falta o pagamento por Multibanco',
            'multibanco_how' => 'Paga num multibanco ou no homebanking, em "Pagamento de serviços", com estes dados:',
            'ship_to' => 'Envio para: **:postal_code :city**',
            'hand_delivery' => 'Entrega em mão em Gaia — combinamos contigo o dia e a hora por :method.',
            'hand_to' => 'Entrega em mão em: :postal_code :city',
            'hand_delivery_plain' => 'Entrega em mão em Gaia — combinamos contigo o dia e a hora.',
            'not_yours' => 'Se não fizeste esta encomenda, ignora este email e não pagues nada.',
            'multibanco_next' => 'Assim que o pagamento chegar, avisamos-te e começamos a preparar tudo.',
            'pending_next' => 'Assim que o pagamento estiver confirmado, começamos a preparar tudo.',
        ],
        // O painel da referencia (a confirmacao e o aviso de que expira).
        'multibanco' => [
            'entity' => 'Entidade: **:value**',
            'reference' => 'Referência: **:value**',
            'amount' => 'Valor: **:value**',
            'until' => 'Pagar até: **:value**',
        ],
        'payment_received' => [
            'title' => 'Recebemos o teu pagamento',
            'hand_delivery' => 'Como escolheste a entrega em mão, combinamos contigo o dia e a hora quando estiver pronta.',
        ],
        'in_production' => [
            'title' => 'A tua encomenda já está a ser feita',
            'hand_delivery' => 'Como escolheste a entrega em mão, combinamos contigo o dia e a hora quando estiver pronta.',
        ],
        'cancelled' => [
            'title' => 'A tua encomenda foi cancelada',
        ],
        'refunded' => [
            'title' => 'Fizemos o reembolso da tua encomenda',
        ],
        'shipped' => [
            'title' => 'A tua encomenda seguiu viagem',
            'method' => 'Envio: :method',
            'tracking_number' => 'Número de seguimento: **:number**',
            'track' => 'Seguir a encomenda',
        ],
        'invoice_available' => [
            'title' => 'A tua fatura está pronta',
            'button' => 'Descarregar fatura',
        ],
        'shipping_switch' => [
            'subject' => 'Encomenda :number: recebê-la pelos CTT',
            'title' => 'Recebe a tua encomenda pelos CTT',
            'intro' => 'A entrega em mão da tua encomenda :number não se conseguiu combinar. Podes recebê-la pelos CTT pagando os portes: :amount.',
            'button' => 'Pagar :amount e receber pelos CTT',
            'outro' => 'Se preferires esperar, não precisas de fazer nada.',
        ],
        'multibanco_expiring' => [
            'title' => 'A referência Multibanco está a expirar',
            'warning' => 'Se a referência expirar sem pagamento, a encomenda é cancelada. Se já pagaste, ignora este email.',
        ],
    ],

    'automations' => [
        'abandoned_cart' => [
            'title' => 'O teu carrinho ficou guardado',
        ],
        'abandoned_payment' => [
            'title' => 'Ficou uma compra a meio',
        ],
        'browse_abandonment' => [
            'title' => 'Peças que viste',
            'button' => 'Ver na loja',
            'from_price' => 'desde :price',
        ],
        'back_in_stock' => [
            'title' => 'Voltou ao stock',
            'button' => 'Ver a peça',
            'why' => 'Recebes este email porque pediste o aviso. Não voltamos a escrever sobre esta peça.',
        ],
        'care_tips' => [
            'title' => 'Para a peça durar',
        ],
        'newsletter_welcome' => [
            'best_sellers' => 'Os mais procurados',
            'products' => 'Peças da loja',
            'story' => 'A nossa história',
        ],
        'review_request' => [
            'title' => 'Conta-nos o que achaste',
            'button' => 'Deixar a minha opinião',
            'reply' => 'Basta responder a este email.',
        ],
        'win_back' => [
            'title' => 'Há novidades na loja',
        ],
        'first_order_anniversary' => [
            'title' => 'Obrigado por continuares por aqui',
            'years' => 'um ano|:count anos',
        ],
    ],

    // Os rodapes de saida (App\Automations\OptOutLink e as ofertas).
    'opt_out' => [
        'marketing_why' => 'Recebes este email porque aceitaste receber novidades.',
        'marketing_with_preferences' => '[Escolher os temas](:preferences) ou, se não quiseres receber mais emails destes, [sai aqui](:opt_out).',
        'marketing' => 'Se não quiseres receber mais emails destes, [sai aqui](:opt_out).',
        'customer' => 'Recebes este email porque compraste na loja. Se não quiseres receber mais emails destes, [sai aqui](:opt_out).',
        'offers' => 'Recebes este email porque compraste na loja. Se não quiseres receber mais ofertas, [deixa de as receber aqui](:opt_out).',
        'reminder' => 'Recebes este email porque, ao finalizar uma compra na loja, marcaste a caixa para receberes lembretes de compra, e essa compra ficou por terminar. É o único lembrete desta compra. [Não quero mais lembretes](:opt_out).',
    ],

    'login_link' => [
        'subject' => 'Escolhe a tua palavra-passe da :brand',
        'title' => 'Escolher uma palavra-passe nova',
        'intro' => 'Pediste para escolher uma palavra-passe nova na tua conta da :brand. Carrega no botão e escolhe-a na página que abrir.',
        'button' => 'Escolher a palavra-passe',
        'validity' => 'O link vale 20 minutos e só funciona uma vez. Não o partilhes.',
        'not_you' => 'Se não foste tu a pedir, ignora este email. A tua palavra-passe não muda.',
    ],

    'password_setup' => [
        'subject' => 'A tua conta da :brand agora tem palavra-passe',
        'title' => 'Escolhe a tua palavra-passe',
        'intro' => 'Na :brand, agora entras na tua conta com o email e uma palavra-passe, em vez do link por email. A tua conta continua igual, com as encomendas e as moradas: só falta escolheres a palavra-passe.',
        'button' => 'Escolher a palavra-passe',
        'validity' => 'O link vale 7 dias e só funciona uma vez. Não o partilhes. Depois disso, usa “Esqueci-me da palavra-passe” na página de entrada.',
        'not_you' => 'Se não tens conta na :brand, ignora este email.',
    ],

    'registration' => [
        'subject' => 'Confirma a tua conta da :brand',
        'title' => 'Confirma a tua conta',
        'intro' => 'Criaste uma conta na :brand. Carrega no botão e, na página que abrir, escreve a palavra-passe que escolheste para a ativar.',
        'button' => 'Confirmar a conta',
        'validity' => 'O link vale 24 horas e só funciona uma vez.',
        'not_you' => 'Se não foste tu a criar a conta, ignora este email. Sem confirmação, a conta não fica ativa.',
    ],

    'account_exists' => [
        'subject' => 'Já tens conta na :brand',
        'title' => 'Já tens conta',
        'intro' => 'Alguém (talvez tu) tentou criar uma conta na :brand com este email, mas esse email já tem conta. Não mudámos nada.',
        'button' => 'Entrar na conta',
        'recover' => 'Não te lembras da palavra-passe? [Escolhe uma nova](:url).',
        'not_you' => 'Se não foste tu, ignora este email.',
    ],

    'newsletter' => [
        'confirm' => [
            'title' => 'Confirma a tua inscrição',
            'button' => 'Confirmar inscrição',
            'validity' => 'O link vale 7 dias. Se não foste tu, ignora este email: sem a confirmação, não recebes nada.',
        ],
        'invite' => [
            'title' => 'A loja abriu',
            'button' => 'Quero receber a newsletter',
            'validity' => 'Sem este clique, não te mandamos mais nada. O link vale 7 dias.',
        ],
        // As campanhas (App\Newsletter\NewsletterRenderer): o rodape pela
        // familia, o cupao e o "desde" dos precos.
        'issue' => [
            'marketing' => 'Recebes este email porque aceitaste receber novidades. [Escolher os temas](:preferences) ou, se não quiseres receber mais, [sai aqui](:unsubscribe).',
            'customer' => 'Recebes este email porque és cliente da loja. Se não quiseres receber mais ofertas, [sai aqui](:unsubscribe).',
            'transactional' => 'Recebes este email porque tens uma encomenda em curso na loja.',
            'text_preferences' => 'Escolher os temas: :url',
            'text_unsubscribe' => 'Não queres receber mais? Sai aqui: :url',
            'text_offers' => 'Não queres receber mais ofertas? Sai aqui: :url',
            'coupon_until' => 'Válido até :date',
            'coupon_no_expiry' => 'Sem validade',
            'coupon_line' => 'Código: :code (:validity)',
            'coupon_line_until' => 'válido até :date',
            'coupon_line_no_expiry' => 'sem validade',
            'from' => 'desde :amount',
        ],
    ],

    // Os codigos de desconto: as condicoes, com a validade.
    'promo' => [
        'worth' => 'Vale **:value** de desconto, nestas condições:',
        'min_subtotal' => 'compras a partir de :amount;',
        'valid_until' => 'válido até :date;',
        'single_use' => 'só funciona com este email e só uma vez;',
        'no_stacking' => 'não acumula com outros códigos.',
        'repeat' => [
            'title' => 'Obrigado pela tua compra',
        ],
        'repeat_reminder' => [
            'title' => 'O teu código está quase a expirar',
            'worth' => 'Vale **:value** de desconto até :date. Só funciona com este email e só uma vez.',
        ],
        'welcome' => [
            'title' => 'Bem-vindo à 12studio',
        ],
    ],

    'templates' => [],
];
