<?php

/*
|--------------------------------------------------------------------------
| Textes des e-mails
|--------------------------------------------------------------------------
|
| `templates.<key>.<field>` : le texte par défaut de chaque template du
| App\Email\Templates\TemplateCatalog, traduit. Les mêmes `{{variables}}`
| (jamais traduites) et le même `**gras**`. Une clé qui manque retombe sur
| le texte portugais.
|
*/

return [
    'templates' => [
        'order_confirmation' => [
            'subject' => 'Commande {{encomenda}} confirmée',
            'subject_multibanco' => 'Commande {{encomenda}} : paiement en attente',
            'intro' => 'Bonjour, nous avons bien enregistré ta commande **{{encomenda}}**.',
            'outro' => "Merci,\n{{marca}}",
        ],
        'order_payment_received' => [
            'subject' => 'Paiement reçu : commande {{encomenda}}',
            'intro' => "Bonjour {{nome}}, le paiement de la commande **{{encomenda}}** ({{total}}) nous est bien parvenu.\n\nNous préparons déjà tout. Nous te préviendrons dès que la commande sera expédiée.",
            'outro' => "Merci,\n{{marca}}",
        ],
        'order_shipped' => [
            'subject' => 'Ta commande {{encomenda}} est en route',
            'intro' => 'Bonjour {{nome}}, la commande **{{encomenda}}** a quitté notre atelier.',
            'outro' => "Merci,\n{{marca}}",
        ],
        'order_in_production' => [
            'subject' => 'La commande {{encomenda}} est en cours de fabrication',
            'intro' => 'Bonjour {{nome}}, nous avons commencé à fabriquer la commande **{{encomenda}}**. Nous te préviendrons dès qu’elle sera expédiée.',
            'outro' => "Merci,\n{{marca}}",
        ],
        'order_cancelled' => [
            'subject' => 'La commande {{encomenda}} a été annulée',
            'intro' => "Bonjour {{nome}}, la commande **{{encomenda}}** a été annulée.\n\nSi tu n’as pas demandé l’annulation ou si tu as une question, réponds à cet e-mail.",
            'outro' => "Merci,\n{{marca}}",
        ],
        'order_refunded' => [
            'subject' => 'Remboursement de la commande {{encomenda}}',
            'intro' => 'Bonjour {{nome}}, nous avons remboursé la commande **{{encomenda}}** ({{total}}). Selon le moyen de paiement, il peut falloir quelques jours avant que le montant apparaisse sur ton compte.',
            'outro' => "Merci,\n{{marca}}",
        ],
        'multibanco_expiring' => [
            'subject' => 'Commande {{encomenda}} : la référence Multibanco expire bientôt',
            'intro' => 'Bonjour, la référence Multibanco de la commande **{{encomenda}}** expire le {{validade}}. Si tu veux toujours la commande, paie d’ici là avec ces informations :',
            'outro' => "Merci,\n{{marca}}",
        ],
        'abandoned_payment' => [
            'subject' => 'Un achat est resté en suspens chez {{marca}}',
            'intro' => 'Tu as commencé un achat chez {{marca}} et le paiement n’est pas allé jusqu’au bout. Nous avons gardé ce que tu avais choisi :',
            'outro' => "Si tu as une question, réponds à cet e-mail.\n\nMerci,\n{{marca}}",
        ],
        'abandoned_cart' => [
            'subject' => 'Tu as laissé des pièces dans ton panier {{marca}}',
            'intro' => 'Bonjour {{nome}}, nous avons gardé ton panier. Quand tu veux, il suffit de revenir :',
            'outro' => "Merci,\n{{marca}}",
        ],
        'care_tips' => [
            'subject' => 'Comment prendre soin de ta pièce {{marca}}',
            'intro' => "Bonjour {{nome}}, la commande **{{encomenda}}** a dû arriver. Voici quelques conseils pour que ta pièce dure de longues années :\n\n– À l’abri du soleil direct et des sources de chaleur, comme un radiateur ou une voiture en plein soleil : le plastique peut se déformer.\n– Pour la nettoyer, un chiffon doux et légèrement humide suffit. Évite l’alcool et les produits agressifs.\n– Si la pièce a des parties qui s’emboîtent, emboîte-les et déboîte-les en douceur.",
            'outro' => "Pour toute question, réponds à cet e-mail.\n\nMerci,\n{{marca}}",
        ],
        'review_request' => [
            'subject' => 'Qu’as-tu pensé de la commande {{encomenda}} ?',
            'intro' => 'Bonjour {{nome}}, la commande **{{encomenda}}** est arrivée il y a quelques jours. Nous aimerions beaucoup savoir ce que tu en as pensé : ton avis nous aide à nous améliorer et aide d’autres personnes à choisir.',
            'outro' => "Merci,\n{{marca}}",
        ],
        'win_back' => [
            'subject' => 'Du nouveau chez {{marca}}',
            'intro' => 'Bonjour {{nome}}, ta dernière visite chez {{marca}} remonte à un moment. Entre-temps, de nouvelles pièces sont arrivées dans la boutique.',
            'outro' => "Merci,\n{{marca}}",
        ],
        'back_in_stock' => [
            'subject' => 'De retour : {{produto}}',
            'intro' => 'Tu nous as demandé de te prévenir : **{{produto}}** est de nouveau disponible chez {{marca}}.',
            'outro' => "Merci,\n{{marca}}",
        ],
        'repeat_offer' => [
            'subject' => 'Merci pour ton achat : {{valor}} sur le prochain',
            'intro' => 'Nous espérons que la commande **{{encomenda}}** te plaît. Pour la prochaine fois, voici un code pour toi :',
            'outro' => "Merci,\n{{marca}}",
        ],
        'repeat_offer_reminder' => [
            'subject' => 'Ton code de {{valor}} expire bientôt',
            'intro' => 'Après la commande **{{encomenda}}**, nous t’avons laissé ce code pour ton prochain achat. Il est encore temps :',
            'outro' => "Merci,\n{{marca}}",
        ],
        'welcome_promo_code' => [
            'subject' => 'Une remise de bienvenue t’attend chez 12studio',
            'intro' => 'Merci d’avoir créé un compte. Pour ton premier achat, voici un code pour toi :',
            'outro' => "Merci,\n12studio",
        ],
        'newsletter_confirmation' => [
            'subject' => 'Confirme ton inscription à la newsletter',
            'intro' => 'Tu as demandé à recevoir les e-mails de {{marca}} : le résumé mensuel, les nouveautés, les promotions et les rappels. Dans chaque e-mail, tu peux choisir les thèmes ou te désinscrire. Clique sur le bouton pour confirmer :',
            'outro' => "Merci,\n{{marca}}",
        ],
        'newsletter_invite' => [
            'subject' => 'La boutique est ouverte : tu veux recevoir les nouveautés ?',
            'intro' => "Tu nous as laissé ton e-mail pour savoir quand {{marca}} ouvrirait. C’est fait !\n\nSi tu le souhaites, tu peux aussi recevoir les e-mails de {{marca}} : le résumé mensuel, les nouveautés et les promotions, et tu choisis les thèmes quand tu veux. Clique sur le bouton pour confirmer :",
            'outro' => "Merci,\n{{marca}}",
        ],
        'newsletter_welcome_1' => [
            'subject' => 'Merci de rejoindre {{marca}}',
            'intro' => "Bonjour, merci d’avoir confirmé ton inscription.\n\n{{marca}} fabrique des pièces en impression 3D, imprimées par nos soins, couche par couche. C’est ici que nous te tiendrons au courant des nouveautés de la boutique.",
            'outro' => "Si tu veux nous dire bonjour, réponds à cet e-mail.\n\nMerci,\n{{marca}}",
        ],
        'newsletter_welcome_2' => [
            'subject' => 'Quelques pièces de {{marca}}',
            'intro' => 'Bonjour, voici quelques pièces de {{marca}} à découvrir :',
            'outro' => "Merci,\n{{marca}}",
        ],
    ],
];
