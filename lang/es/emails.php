<?php

/*
|--------------------------------------------------------------------------
| Textos de los emails
|--------------------------------------------------------------------------
|
| `templates.<key>.<field>`: el texto por omisión de cada template del
| App\Email\Templates\TemplateCatalog, traducido. Las mismas `{{variables}}`
| (nunca se traducen) y el mismo `**negrita**`. Una clave que falte cae en
| el texto portugués.
|
| El resto (`common`, `orders`, `automations`, `opt_out`, ...) es el marco
| fijo de los emails para clientes: títulos, tablas, botones, pies de baja.
| Sin HTML: las vistas escapan lo que viene de fuera.
|
*/

return [
    'variables' => [
        'nome' => ['fallback' => 'cliente'],
    ],

    'common' => [
        'thanks' => 'Gracias,',
        'tagline' => 'Designed with purpose.',
        'view_shop' => 'Ver la tienda',
        'back_to_cart' => 'Volver al carrito',
        'cart_prices_note' => 'Los precios y el stock son los de hoy: lo confirmas todo antes de pagar.',
        'order_number' => 'Pedido: **:number**',
        'view_reference' => 'Ver la referencia',
    ],

    'orders' => [
        'confirmation' => [
            'title' => 'Gracias por tu pedido',
            'item' => 'Artículo',
            'qty' => 'Cant.',
            'line_total' => 'Total',
            'gift' => 'Regalo',
            'discount' => 'Descuento (:code): −:amount',
            'shipping' => 'Gastos de envío: :amount',
            'total' => '**Total: :amount**',
            'multibanco_title' => 'Falta el pago por Multibanco',
            'multibanco_how' => 'Paga en un cajero Multibanco o en tu banca online, en «Pagamento de serviços» (pago de servicios), con estos datos:',
            'ship_to' => 'Envío a: **:postal_code :city**',
            'hand_delivery' => 'Entrega en mano en Gaia — acordamos contigo el día y la hora por :method.',
            'hand_to' => 'Entrega en mano en: :postal_code :city',
            'hand_delivery_plain' => 'Entrega en mano en Gaia — acordamos contigo el día y la hora.',
            'not_yours' => 'Si no has hecho este pedido, ignora este email y no pagues nada.',
            'multibanco_next' => 'En cuanto llegue el pago, te avisamos y empezamos a prepararlo todo.',
            'pending_next' => 'En cuanto se confirme el pago, empezamos a prepararlo todo.',
        ],
        'multibanco' => [
            'entity' => 'Entidad: **:value**',
            'reference' => 'Referencia: **:value**',
            'amount' => 'Importe: **:value**',
            'until' => 'Pagar hasta el: **:value**',
        ],
        'payment_received' => [
            'title' => 'Hemos recibido tu pago',
            'hand_delivery' => 'Como elegiste la entrega en mano, acordaremos contigo el día y la hora cuando esté listo.',
        ],
        'in_production' => [
            'title' => 'Ya estamos haciendo tu pedido',
            'hand_delivery' => 'Como elegiste la entrega en mano, acordaremos contigo el día y la hora cuando esté listo.',
        ],
        'cancelled' => [
            'title' => 'Tu pedido se ha cancelado',
        ],
        'refunded' => [
            'title' => 'Hemos hecho el reembolso de tu pedido',
        ],
        'shipped' => [
            'title' => 'Tu pedido ya está en camino',
            'method' => 'Envío: :method',
            'tracking_number' => 'Número de seguimiento: **:number**',
            'track' => 'Seguir el pedido',
        ],
        'invoice_available' => [
            'title' => 'Tu factura está lista',
            'button' => 'Descargar factura',
        ],
        'shipping_switch' => [
            'subject' => 'Pedido :number: recíbelo por CTT',
            'title' => 'Recibe tu pedido por CTT',
            'intro' => 'No hemos podido acordar la entrega en mano de tu pedido :number. Puedes recibirlo por CTT pagando los gastos de envío: :amount.',
            'button' => 'Pagar :amount y recibirlo por CTT',
            'outro' => 'Si prefieres esperar, no tienes que hacer nada.',
        ],
        'multibanco_expiring' => [
            'title' => 'La referencia Multibanco está a punto de caducar',
            'warning' => 'Si la referencia caduca sin que se haya pagado, el pedido se cancela. Si ya has pagado, ignora este email.',
        ],
    ],

    'automations' => [
        'abandoned_cart' => [
            'title' => 'Tu carrito se ha guardado',
        ],
        'abandoned_payment' => [
            'title' => 'Se ha quedado una compra a medias',
        ],
        'browse_abandonment' => [
            'title' => 'Piezas que viste',
            'button' => 'Ver en la tienda',
            'from_price' => 'desde :price',
        ],
        'back_in_stock' => [
            'title' => 'Ha vuelto al stock',
            'button' => 'Ver la pieza',
            'why' => 'Recibes este email porque pediste el aviso. No volveremos a escribirte sobre esta pieza.',
        ],
        'care_tips' => [
            'title' => 'Para que la pieza dure',
        ],
        'newsletter_welcome' => [
            'best_sellers' => 'Las más buscadas',
            'products' => 'Piezas de la tienda',
            'story' => 'Nuestra historia',
        ],
        'review_request' => [
            'title' => 'Cuéntanos qué te ha parecido',
            'button' => 'Dejar mi opinión',
            'reply' => 'Basta con responder a este email.',
        ],
        'win_back' => [
            'title' => 'Hay novedades en la tienda',
        ],
        'first_order_anniversary' => [
            'title' => 'Gracias por seguir por aquí',
            'years' => 'un año|:count años',
        ],
    ],

    'opt_out' => [
        'marketing_why' => 'Recibes este email porque aceptaste recibir novedades.',
        'marketing_with_preferences' => '[Elegir los temas](:preferences) o, si no quieres recibir más emails como este, [date de baja aquí](:opt_out).',
        'marketing' => 'Si no quieres recibir más emails como este, [date de baja aquí](:opt_out).',
        'customer' => 'Recibes este email porque compraste en la tienda. Si no quieres recibir más emails como este, [date de baja aquí](:opt_out).',
        'offers' => 'Recibes este email porque compraste en la tienda. Si no quieres recibir más ofertas, [deja de recibirlas aquí](:opt_out).',
        'reminder' => 'Recibes este email porque, al finalizar una compra en la tienda, marcaste la casilla para recibir recordatorios de compra, y esa compra se quedó sin terminar. Es el único recordatorio de esta compra. [No quiero más recordatorios](:opt_out).',
    ],

    'login_link' => [
        'subject' => 'Elige tu contraseña de :brand',
        'title' => 'Elegir una contraseña nueva',
        'intro' => 'Has pedido elegir una contraseña nueva para tu cuenta de :brand. Pulsa el botón y elígela en la página que se abra.',
        'button' => 'Elegir la contraseña',
        'validity' => 'El enlace vale 20 minutos y solo funciona una vez. No lo compartas.',
        'not_you' => 'Si no lo has pedido tú, ignora este email. Tu contraseña no cambia.',
    ],

    'password_setup' => [
        'subject' => 'Tu cuenta de :brand ahora tiene contraseña',
        'title' => 'Elige tu contraseña',
        'intro' => 'En :brand ahora se entra en la cuenta con el email y una contraseña, en lugar del enlace por email. Tu cuenta sigue igual, con tus pedidos y direcciones: solo falta que elijas la contraseña.',
        'button' => 'Elegir la contraseña',
        'validity' => 'El enlace vale 7 días y solo funciona una vez. No lo compartas. Después, usa «He olvidado mi contraseña» en la página de entrada.',
        'not_you' => 'Si no tienes cuenta en :brand, ignora este email.',
    ],

    'registration' => [
        'subject' => 'Confirma tu cuenta de :brand',
        'title' => 'Confirma tu cuenta',
        'intro' => 'Has creado una cuenta en :brand. Pulsa el botón y, en la página que se abra, escribe la contraseña que elegiste para activarla.',
        'button' => 'Confirmar la cuenta',
        'validity' => 'El enlace vale 24 horas y solo funciona una vez.',
        'not_you' => 'Si no has creado tú la cuenta, ignora este email. Sin confirmación, la cuenta no queda activa.',
    ],

    'account_exists' => [
        'subject' => 'Ya tienes cuenta en :brand',
        'title' => 'Ya tienes cuenta',
        'intro' => 'Alguien (quizá tú) ha intentado crear una cuenta en :brand con este email, pero ya tiene cuenta. No hemos cambiado nada.',
        'button' => 'Entrar en la cuenta',
        'recover' => '¿No recuerdas la contraseña? [Elige una nueva](:url).',
        'not_you' => 'Si no has sido tú, ignora este email.',
    ],

    'newsletter' => [
        'confirm' => [
            'title' => 'Confirma tu suscripción',
            'button' => 'Confirmar la suscripción',
            'validity' => 'El enlace vale 7 días. Si no has sido tú, ignora este email: sin la confirmación, no recibirás nada.',
        ],
        'invite' => [
            'title' => 'La tienda ha abierto',
            'button' => 'Quiero recibir la newsletter',
            'validity' => 'Sin este clic, no te enviaremos nada más. El enlace vale 7 días.',
        ],
        'issue' => [
            'marketing' => 'Recibes este email porque aceptaste recibir novedades. [Elegir los temas](:preferences) o, si no quieres recibir más, [date de baja aquí](:unsubscribe).',
            'customer' => 'Recibes este email porque eres cliente de la tienda. Si no quieres recibir más ofertas, [date de baja aquí](:unsubscribe).',
            'transactional' => 'Recibes este email porque tienes un pedido en curso en la tienda.',
            'text_preferences' => 'Elegir los temas: :url',
            'text_unsubscribe' => '¿No quieres recibir más? Date de baja aquí: :url',
            'text_offers' => '¿No quieres recibir más ofertas? Date de baja aquí: :url',
            'coupon_until' => 'Válido hasta el :date',
            'coupon_no_expiry' => 'Sin fecha de caducidad',
            'coupon_line' => 'Código: :code (:validity)',
            'coupon_line_until' => 'válido hasta el :date',
            'coupon_line_no_expiry' => 'sin fecha de caducidad',
            'from' => 'desde :amount',
        ],
    ],

    'promo' => [
        'worth' => 'Vale **:value** de descuento, con estas condiciones:',
        'min_subtotal' => 'compras a partir de :amount;',
        'valid_until' => 'válido hasta el :date;',
        'single_use' => 'solo funciona con este email y solo una vez;',
        'no_stacking' => 'no se acumula con otros códigos.',
        'repeat' => [
            'title' => 'Gracias por tu compra',
        ],
        'repeat_reminder' => [
            'title' => 'Tu código está a punto de caducar',
            'worth' => 'Vale **:value** de descuento hasta el :date. Solo funciona con este email y solo una vez.',
        ],
        'welcome' => [
            'title' => 'Te damos la bienvenida a 12studio',
        ],
    ],

    'templates' => [
        'order_confirmation' => [
            'subject' => 'Pedido {{encomenda}} confirmado',
            'subject_multibanco' => 'Pedido {{encomenda}}: falta el pago',
            'intro' => 'Hola, hemos registrado tu pedido **{{encomenda}}**.',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'order_payment_received' => [
            'subject' => 'Pago recibido: pedido {{encomenda}}',
            'intro' => "Hola, {{nome}}. Ha llegado el pago del pedido **{{encomenda}}** ({{total}}).\n\nYa lo estamos preparando todo. Te avisaremos cuando el pedido salga.",
            'outro' => "Gracias,\n{{marca}}",
        ],
        'order_shipped' => [
            'subject' => 'Tu pedido {{encomenda}} ya está en camino',
            'intro' => 'Hola, {{nome}}. El pedido **{{encomenda}}** ya ha salido de nuestro taller.',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'invoice_available' => [
            'subject' => 'La factura del pedido {{encomenda}}',
            'intro' => 'Hola, {{nome}}. La factura del pedido **{{encomenda}}** ya está lista.',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'order_in_production' => [
            'subject' => 'Ya estamos haciendo el pedido {{encomenda}}',
            'intro' => 'Hola, {{nome}}. Hemos empezado a hacer el pedido **{{encomenda}}**. Te avisaremos cuando salga.',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'order_cancelled' => [
            'subject' => 'El pedido {{encomenda}} se ha cancelado',
            'intro' => "Hola, {{nome}}. El pedido **{{encomenda}}** se ha cancelado.\n\nSi no has pedido la cancelación o tienes alguna duda, responde a este email.",
            'outro' => "Gracias,\n{{marca}}",
        ],
        'order_refunded' => [
            'subject' => 'Reembolso del pedido {{encomenda}}',
            'intro' => 'Hola, {{nome}}. Hemos hecho el reembolso del pedido **{{encomenda}}** ({{total}}). Según el método de pago, puede tardar unos días en aparecer en tu cuenta.',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'multibanco_expiring' => [
            'subject' => 'Pedido {{encomenda}}: la referencia Multibanco caduca pronto',
            'intro' => 'Hola, la referencia Multibanco del pedido **{{encomenda}}** caduca el {{validade}}. Si todavía quieres el pedido, paga antes de esa fecha con estos datos:',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'abandoned_payment' => [
            'subject' => 'Se ha quedado una compra a medias en {{marca}}',
            'intro' => 'Empezaste una compra en {{marca}} y el pago no llegó a completarse. Hemos guardado lo que elegiste:',
            'outro' => "Si tienes alguna duda, responde a este email.\n\nGracias,\n{{marca}}",
        ],
        'abandoned_cart' => [
            'subject' => 'Te has dejado piezas en el carrito de {{marca}}',
            'intro' => 'Hola, {{nome}}. Hemos guardado tu carrito. Cuando quieras, solo tienes que volver:',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'browse_abandonment' => [
            'subject' => '¿Todavía lo estás pensando?',
            'intro' => 'Hola {{nome}}, vimos que estuviste mirando estas piezas. Aquí quedan para cuando quieras volver.',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'care_tips' => [
            'subject' => 'Cómo cuidar tu pieza de {{marca}}',
            'intro' => "Hola, {{nome}}. El pedido **{{encomenda}}** ya debería haber llegado. Aquí tienes unos consejos para que la pieza dure muchos años:\n\n– Lejos del sol directo y de fuentes de calor, como radiadores o un coche al sol: el plástico puede deformarse.\n– Para limpiarla, basta con un paño suave y ligeramente húmedo. Evita el alcohol y los productos agresivos.\n– Si la pieza tiene partes que encajan, encájalas y desencájalas con calma.",
            'outro' => "Si tienes cualquier duda, responde a este email.\n\nGracias,\n{{marca}}",
        ],
        'review_request' => [
            'subject' => '¿Qué te ha parecido el pedido {{encomenda}}?',
            'intro' => 'Hola, {{nome}}. Ya han pasado unos días desde que llegó el pedido **{{encomenda}}**. Nos encantaría saber qué te ha parecido: tu opinión nos ayuda a mejorar y ayuda a otras personas a elegir.',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'win_back' => [
            'subject' => 'Hay novedades en {{marca}}',
            'intro' => 'Hola, {{nome}}. Hace tiempo que no pasas por {{marca}}. Mientras tanto, han llegado piezas nuevas a la tienda.',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'first_order_anniversary' => [
            'subject' => 'Hoy hace {{anos}} que hiciste tu primer pedido',
            'intro' => 'Hola, {{nome}}. Hace {{anos}} elegiste {{marca}} por primera vez. Gracias por seguir por aquí.',
            'outro' => 'Descubre las novedades de la tienda.',
        ],
        'back_in_stock' => [
            'subject' => 'Ha vuelto: {{produto}}',
            'intro' => 'Nos pediste que te avisáramos: **{{produto}}** ya está disponible en {{marca}}.',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'repeat_offer' => [
            'subject' => 'Gracias por tu compra: {{valor}} de descuento en la próxima',
            'intro' => 'Esperamos que estés disfrutando del pedido **{{encomenda}}**. Para la próxima vez, tienes este código:',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'repeat_offer_reminder' => [
            'subject' => 'Tu código de {{valor}} está a punto de caducar',
            'intro' => 'Después del pedido **{{encomenda}}**, te dejamos este código para tu próxima compra. Todavía estás a tiempo:',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'welcome_promo_code' => [
            'subject' => 'Tienes un descuento de bienvenida en 12studio',
            'intro' => 'Gracias por crear una cuenta. Para tu primera compra, tienes este código:',
            'outro' => "Gracias,\n12studio",
        ],
        'newsletter_confirmation' => [
            'subject' => 'Confirma tu suscripción a la newsletter',
            'intro' => 'Has pedido recibir los emails de {{marca}}: el resumen mensual, novedades, promociones y recordatorios. En cada email puedes elegir los temas o darte de baja. Pulsa el botón para confirmar:',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'newsletter_invite' => [
            'subject' => 'La tienda ya está abierta: ¿quieres recibir las novedades?',
            'intro' => "Nos dejaste tu email para saber cuándo abría {{marca}}. ¡Ya ha abierto!\n\nSi quieres, también puedes recibir los emails de {{marca}}: el resumen mensual, novedades y promociones, y eliges los temas cuando quieras. Pulsa el botón para confirmar:",
            'outro' => "Gracias,\n{{marca}}",
        ],
        'newsletter_welcome_1' => [
            'subject' => 'Gracias por unirte a {{marca}}',
            'intro' => "Hola, gracias por confirmar tu suscripción.\n\n{{marca}} hace piezas con impresión 3D, impresas por nosotros, capa a capa. Por aquí te iremos contando las novedades de la tienda.",
            'outro' => "Si quieres saludarnos, responde a este email.\n\nGracias,\n{{marca}}",
        ],
        'newsletter_welcome_2' => [
            'subject' => 'Algunas piezas de {{marca}}',
            'intro' => 'Hola, aquí tienes algunas piezas de {{marca}} para que las conozcas:',
            'outro' => "Gracias,\n{{marca}}",
        ],
    ],
];
