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
*/

return [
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
        'back_in_stock' => [
            'subject' => 'Ha vuelto: {{produto}}',
            'intro' => 'Nos pediste que te avisáramos: **{{produto}}** ya está disponible en {{marca}}.',
            'outro' => "Gracias,\n{{marca}}",
        ],
        'repeat_offer' => [
            'subject' => 'Gracias por tu compra: {{valor}} en la próxima',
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
