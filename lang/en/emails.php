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
| The rest (`common`, `orders`, `automations`, `opt_out`, ...) is the fixed
| frame of the customer emails: titles, tables, buttons, opt-out footers.
| No HTML here: the views escape what comes from outside.
|
*/

return [
    'variables' => [
        'nome' => ['fallback' => 'there'],
    ],

    'common' => [
        'thanks' => 'Thank you,',
        'tagline' => 'Designed with purpose.',
        'view_shop' => 'View the shop',
        'back_to_cart' => 'Back to your cart',
        'cart_prices_note' => 'Prices and stock are today’s: you’ll confirm everything before you pay.',
        'order_number' => 'Order: **:number**',
        'view_reference' => 'View the reference',
    ],

    'orders' => [
        'confirmation' => [
            'title' => 'Thank you for your order',
            'item' => 'Item',
            'qty' => 'Qty',
            'line_total' => 'Total',
            'gift' => 'Free gift',
            'discount' => 'Discount (:code): −:amount',
            'shipping' => 'Shipping: :amount',
            'total' => '**Total: :amount**',
            'multibanco_title' => 'Multibanco payment pending',
            'multibanco_how' => 'Pay at a Multibanco ATM or through your online banking, under “Pagamento de serviços” (payment of services), with these details:',
            'ship_to' => 'Shipping to: **:postal_code :city**',
            'hand_delivery' => 'Hand delivery in Gaia — we’ll arrange the day and time with you by :method.',
            'hand_to' => 'Hand delivery in: :postal_code :city',
            'hand_delivery_plain' => 'Hand delivery in Gaia — we’ll arrange the day and time with you.',
            'not_yours' => 'If you didn’t place this order, ignore this email and don’t pay anything.',
            'multibanco_next' => 'As soon as the payment comes through, we’ll let you know and start getting everything ready.',
            'pending_next' => 'As soon as the payment is confirmed, we’ll start getting everything ready.',
        ],
        'multibanco' => [
            'entity' => 'Entity: **:value**',
            'reference' => 'Reference: **:value**',
            'amount' => 'Amount: **:value**',
            'until' => 'Pay by: **:value**',
        ],
        'payment_received' => [
            'title' => 'We’ve received your payment',
            'hand_delivery' => 'As you chose hand delivery, we’ll arrange the day and time with you once it’s ready.',
        ],
        'in_production' => [
            'title' => 'Your order is being made',
            'hand_delivery' => 'As you chose hand delivery, we’ll arrange the day and time with you once it’s ready.',
        ],
        'cancelled' => [
            'title' => 'Your order has been cancelled',
        ],
        'refunded' => [
            'title' => 'We’ve refunded your order',
        ],
        'shipped' => [
            'title' => 'Your order is on its way',
            'method' => 'Shipping: :method',
            'tracking_number' => 'Tracking number: **:number**',
            'track' => 'Track your order',
        ],
        'invoice_available' => [
            'title' => 'Your invoice is ready',
            'button' => 'Download invoice',
        ],
        'shipping_switch' => [
            'subject' => 'Order :number: get it by CTT',
            'title' => 'Get your order by CTT',
            'intro' => 'We could not arrange the hand delivery of your order :number. You can get it by CTT post by paying the postage: :amount.',
            'button' => 'Pay :amount and get it by CTT',
            'outro' => 'If you would rather wait, you do not need to do anything.',
        ],
        'multibanco_expiring' => [
            'title' => 'Your Multibanco reference is about to expire',
            'warning' => 'If the reference expires without payment, the order is cancelled. If you’ve already paid, ignore this email.',
        ],
    ],

    'automations' => [
        'abandoned_cart' => [
            'title' => 'Your cart has been saved',
        ],
        'abandoned_payment' => [
            'title' => 'A purchase was left unfinished',
        ],
        'browse_abandonment' => [
            'title' => 'Pieces you looked at',
            'button' => 'View in the shop',
            'from_price' => 'from :price',
        ],
        'back_in_stock' => [
            'title' => 'Back in stock',
            'button' => 'View the piece',
            'why' => 'You’re receiving this email because you asked to be notified. We won’t write to you about this piece again.',
        ],
        'care_tips' => [
            'title' => 'Making your piece last',
        ],
        'newsletter_welcome' => [
            'best_sellers' => 'Our most popular pieces',
            'products' => 'Pieces from the shop',
            'story' => 'Our story',
        ],
        'review_request' => [
            'title' => 'Tell us what you thought',
            'button' => 'Leave my review',
            'reply' => 'Just reply to this email.',
        ],
        'win_back' => [
            'title' => 'What’s new in the shop',
        ],
        'first_order_anniversary' => [
            'title' => 'Thank you for staying with us',
            'years' => 'one year|:count years',
        ],
    ],

    'opt_out' => [
        'marketing_why' => 'You’re receiving this email because you agreed to receive news from us.',
        'marketing_with_preferences' => '[Choose your topics](:preferences) or, if you’d rather not receive emails like this, [unsubscribe here](:opt_out).',
        'marketing' => 'If you’d rather not receive emails like this, [unsubscribe here](:opt_out).',
        'customer' => 'You’re receiving this email because you bought from the shop. If you’d rather not receive emails like this, [unsubscribe here](:opt_out).',
        'offers' => 'You’re receiving this email because you bought from the shop. If you’d rather not receive any more offers, [stop receiving them here](:opt_out).',
        'reminder' => 'You are receiving this email because, while checking out at the shop, you ticked the box to receive purchase reminders, and that purchase was left unfinished. It is the only reminder about this purchase. [I do not want more reminders](:opt_out).',
    ],

    'login_link' => [
        'subject' => 'Choose your :brand password',
        'title' => 'Choose a new password',
        'intro' => 'You asked to choose a new password for your :brand account. Click the button and choose it on the page that opens.',
        'button' => 'Choose my password',
        'validity' => 'The link is valid for 20 minutes and only works once. Don’t share it.',
        'not_you' => 'If you didn’t ask for this, ignore this email. Your password stays the same.',
    ],

    'password_setup' => [
        'subject' => 'Your :brand account now has a password',
        'title' => 'Choose your password',
        'intro' => 'At :brand you now sign in with your email and a password instead of the email link. Your account stays the same, with your orders and addresses: you just need to choose a password.',
        'button' => 'Choose my password',
        'validity' => 'The link is valid for 7 days and only works once. Don’t share it. After that, use “I forgot my password” on the sign-in page.',
        'not_you' => 'If you don’t have a :brand account, ignore this email.',
    ],

    'registration' => [
        'subject' => 'Confirm your :brand account',
        'title' => 'Confirm your account',
        'intro' => 'You created an account at :brand. Click the button and, on the page that opens, type the password you chose to activate it.',
        'button' => 'Confirm my account',
        'validity' => 'The link is valid for 24 hours and only works once.',
        'not_you' => 'If you didn’t create this account, ignore this email. Without confirmation, the account stays inactive.',
    ],

    'account_exists' => [
        'subject' => 'You already have a :brand account',
        'title' => 'You already have an account',
        'intro' => 'Someone (maybe you) tried to create a :brand account with this email, but it already has one. We didn’t change anything.',
        'button' => 'Sign in to my account',
        'recover' => 'Can’t remember your password? [Choose a new one](:url).',
        'not_you' => 'If it wasn’t you, ignore this email.',
    ],

    'newsletter' => [
        'confirm' => [
            'title' => 'Confirm your subscription',
            'button' => 'Confirm subscription',
            'validity' => 'The link is valid for 7 days. If this wasn’t you, ignore this email: without confirming, you won’t receive anything.',
        ],
        'invite' => [
            'title' => 'The shop is open',
            'button' => 'Yes, send me the newsletter',
            'validity' => 'Without this click, we won’t send you anything else. The link is valid for 7 days.',
        ],
        'issue' => [
            'marketing' => 'You’re receiving this email because you agreed to receive news from us. [Choose your topics](:preferences) or, if you’d rather not receive any more, [unsubscribe here](:unsubscribe).',
            'customer' => 'You’re receiving this email because you’re a customer of the shop. If you’d rather not receive any more offers, [unsubscribe here](:unsubscribe).',
            'transactional' => 'You’re receiving this email because you have an order in progress at the shop.',
            'text_preferences' => 'Choose your topics: :url',
            'text_unsubscribe' => 'Don’t want to receive any more? Unsubscribe here: :url',
            'text_offers' => 'Don’t want to receive any more offers? Unsubscribe here: :url',
            'coupon_until' => 'Valid until :date',
            'coupon_no_expiry' => 'No expiry date',
            'coupon_line' => 'Code: :code (:validity)',
            'coupon_line_until' => 'valid until :date',
            'coupon_line_no_expiry' => 'no expiry date',
            'from' => 'from :amount',
        ],
    ],

    'promo' => [
        'worth' => 'You get **:value** off, on these conditions:',
        'min_subtotal' => 'on purchases of :amount or more;',
        'valid_until' => 'valid until :date;',
        'single_use' => 'only works with this email, and only once;',
        'no_stacking' => 'can’t be combined with other codes.',
        'repeat' => [
            'title' => 'Thank you for your purchase',
        ],
        'repeat_reminder' => [
            'title' => 'Your code is about to expire',
            'worth' => 'You get **:value** off until :date. It only works with this email, and only once.',
        ],
        'welcome' => [
            'title' => 'Welcome to 12studio',
        ],
    ],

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
        'invoice_available' => [
            'subject' => 'Invoice for order {{encomenda}}',
            'intro' => 'Hi {{nome}}, the invoice for order **{{encomenda}}** is ready.',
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
        'browse_abandonment' => [
            'subject' => 'Still thinking about it?',
            'intro' => 'Hi {{nome}}, we noticed you were looking at these pieces. They’re here for whenever you want to come back.',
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
        'first_order_anniversary' => [
            'subject' => 'Today marks {{anos}} since your first order',
            'intro' => 'Hi {{nome}}, it was {{anos}} ago that you first chose {{marca}}. Thank you for staying with us.',
            'outro' => 'See what’s new in the shop.',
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
