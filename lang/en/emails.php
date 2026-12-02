<?php

/*
|--------------------------------------------------------------------------
| Email texts
|--------------------------------------------------------------------------
|
| `templates.<key>.<field>`: the default text of each template in the
| App\Email\Templates\TemplateCatalog, translated. Same `{{variables}}`
| (never translated) and the same `**bold**`. A missing key falls back to
| the Portuguese text.
|
*/

return [
    'templates' => [
        'order_confirmation' => [
            'subject' => 'Order {{encomenda}} confirmed',
            'subject_multibanco' => 'Order {{encomenda}}: payment pending',
            'intro' => 'Hello, we’ve received your order **{{encomenda}}**.',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'order_payment_received' => [
            'subject' => 'Payment received: order {{encomenda}}',
            'intro' => "Hi {{nome}}, the payment for order **{{encomenda}}** ({{total}}) has come through.\n\nWe’re already getting everything ready. We’ll let you know when your order is on its way.",
            'outro' => "Thank you,\n{{marca}}",
        ],
        'order_shipped' => [
            'subject' => 'Your order {{encomenda}} is on its way',
            'intro' => 'Hi {{nome}}, order **{{encomenda}}** has left our workshop.',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'order_in_production' => [
            'subject' => 'Order {{encomenda}} is now being made',
            'intro' => 'Hi {{nome}}, we’ve started making order **{{encomenda}}**. We’ll let you know when it ships.',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'order_cancelled' => [
            'subject' => 'Order {{encomenda}} has been cancelled',
            'intro' => "Hi {{nome}}, order **{{encomenda}}** has been cancelled.\n\nIf you didn’t ask for it to be cancelled or have any questions, just reply to this email.",
            'outro' => "Thank you,\n{{marca}}",
        ],
        'order_refunded' => [
            'subject' => 'Refund for order {{encomenda}}',
            'intro' => 'Hi {{nome}}, we’ve refunded order **{{encomenda}}** ({{total}}). Depending on how you paid, it may take a few days to show up in your account.',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'multibanco_expiring' => [
            'subject' => 'Order {{encomenda}}: your Multibanco reference expires soon',
            'intro' => 'Hello, the Multibanco reference for order **{{encomenda}}** expires on {{validade}}. If you still want the order, please pay by then using these details:',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'abandoned_payment' => [
            'subject' => 'You left a purchase unfinished at {{marca}}',
            'intro' => 'You started a purchase at {{marca}} but the payment didn’t go through. We’ve saved what you chose:',
            'outro' => "If you have any questions, just reply to this email.\n\nThank you,\n{{marca}}",
        ],
        'abandoned_cart' => [
            'subject' => 'You left some pieces in your {{marca}} cart',
            'intro' => 'Hi {{nome}}, we’ve saved your cart. Whenever you’re ready, just come back:',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'care_tips' => [
            'subject' => 'How to look after your {{marca}} piece',
            'intro' => "Hi {{nome}}, order **{{encomenda}}** should have arrived by now. Here are a few tips to make your piece last for years:\n\n– Keep it away from direct sunlight and heat sources, such as radiators or a car parked in the sun: the plastic can warp.\n– To clean it, a soft, slightly damp cloth is all you need. Avoid alcohol and harsh products.\n– If the piece has parts that fit together, fit them and take them apart gently.",
            'outro' => "If you have any questions, just reply to this email.\n\nThank you,\n{{marca}}",
        ],
        'review_request' => [
            'subject' => 'What did you think of order {{encomenda}}?',
            'intro' => 'Hi {{nome}}, it’s been a few days since order **{{encomenda}}** arrived. We’d love to know what you thought: your feedback helps us improve and helps other people choose.',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'win_back' => [
            'subject' => 'What’s new at {{marca}}',
            'intro' => 'Hi {{nome}}, it’s been a while since you last stopped by {{marca}}. In the meantime, new pieces have arrived in the shop.',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'back_in_stock' => [
            'subject' => 'It’s back: {{produto}}',
            'intro' => 'You asked us to let you know: **{{produto}}** is available again at {{marca}}.',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'repeat_offer' => [
            'subject' => 'Thank you for your purchase: {{valor}} off your next one',
            'intro' => 'We hope you’re enjoying order **{{encomenda}}**. For next time, here’s a code for you:',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'repeat_offer_reminder' => [
            'subject' => 'Your {{valor}} code is about to expire',
            'intro' => 'After order **{{encomenda}}**, we gave you this code for your next purchase. There’s still time:',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'welcome_promo_code' => [
            'subject' => 'A welcome discount for you at 12studio',
            'intro' => 'Thank you for creating an account. For your first purchase, here’s a code for you:',
            'outro' => "Thank you,\n12studio",
        ],
        'newsletter_confirmation' => [
            'subject' => 'Confirm your newsletter subscription',
            'intro' => 'You asked to receive emails from {{marca}}: the monthly roundup, news, promotions and reminders. In every email you can choose your topics or unsubscribe. Click the button to confirm:',
            'outro' => "Thank you,\n{{marca}}",
        ],
        'newsletter_invite' => [
            'subject' => 'The shop is open: would you like to hear our news?',
            'intro' => "You left us your email so you’d know when {{marca}} opened. We’re open!\n\nIf you like, you can also get emails from {{marca}}: the monthly roundup, news and promotions, and you choose the topics whenever you want. Click the button to confirm:",
            'outro' => "Thank you,\n{{marca}}",
        ],
        'newsletter_welcome_1' => [
            'subject' => 'Thank you for joining {{marca}}',
            'intro' => "Hello, thank you for confirming your subscription.\n\n{{marca}} makes 3D-printed pieces, printed by us, layer by layer. This is where we’ll keep you posted on what’s new in the shop.",
            'outro' => "If you’d like to say hello, just reply to this email.\n\nThank you,\n{{marca}}",
        ],
        'newsletter_welcome_2' => [
            'subject' => 'A few pieces from {{marca}}',
            'intro' => 'Hello, here are a few pieces from {{marca}} for you to discover:',
            'outro' => "Thank you,\n{{marca}}",
        ],
    ],
];
