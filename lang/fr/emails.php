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
| Le reste (`common`, `orders`, `automations`, `opt_out`, ...) est le cadre
| fixe des e-mails aux clients : titres, tableaux, boutons, pieds de
| désinscription. Pas de HTML : les vues échappent ce qui vient de dehors.
|
*/

return [
    'variables' => [
        'nome' => ['fallback' => 'à toi'],
    ],

    'common' => [
        'thanks' => 'Merci,',
        'tagline' => 'Designed with purpose.',
        'view_shop' => 'Voir la boutique',
        'back_to_cart' => 'Retour au panier',
        'cart_prices_note' => 'Les prix et le stock sont ceux d’aujourd’hui : tu confirmes tout avant de payer.',
        'order_number' => 'Commande : **:number**',
        'view_reference' => 'Voir la référence',
    ],

    'orders' => [
        'confirmation' => [
            'title' => 'Merci pour ta commande',
            'item' => 'Article',
            'qty' => 'Qté',
            'line_total' => 'Total',
            'gift' => 'Offert',
            'discount' => 'Réduction (:code) : −:amount',
            'shipping' => 'Livraison : :amount',
            'total' => '**Total : :amount**',
            'multibanco_title' => 'Paiement Multibanco en attente',
            'multibanco_how' => 'Paie dans un distributeur Multibanco ou sur ta banque en ligne, dans « Pagamento de serviços » (paiement de services), avec ces données :',
            'ship_to' => 'Livraison à : **:postal_code :city**',
            'hand_delivery' => 'Remise en main propre à Gaia — nous convenons avec toi du jour et de l’heure par :method.',
            'hand_to' => 'Remise en main propre à : :postal_code :city',
            'hand_delivery_plain' => 'Remise en main propre à Gaia — nous convenons avec toi du jour et de l’heure.',
            'not_yours' => 'Si tu n’as pas passé cette commande, ignore cet e-mail et ne paie rien.',
            'multibanco_next' => 'Dès que le paiement arrive, nous te prévenons et nous commençons à tout préparer.',
            'pending_next' => 'Dès que le paiement est confirmé, nous commençons à tout préparer.',
        ],
        'multibanco' => [
            'entity' => 'Entité : **:value**',
            'reference' => 'Référence : **:value**',
            'amount' => 'Montant : **:value**',
            'until' => 'À payer avant le : **:value**',
        ],
        'payment_received' => [
            'title' => 'Nous avons reçu ton paiement',
            'hand_delivery' => 'Comme tu as choisi la remise en main propre, nous conviendrons avec toi du jour et de l’heure quand elle sera prête.',
        ],
        'in_production' => [
            'title' => 'Ta commande est en cours de fabrication',
            'hand_delivery' => 'Comme tu as choisi la remise en main propre, nous conviendrons avec toi du jour et de l’heure quand elle sera prête.',
        ],
        'cancelled' => [
            'title' => 'Ta commande a été annulée',
        ],
        'refunded' => [
            'title' => 'Nous avons remboursé ta commande',
        ],
        'shipped' => [
            'title' => 'Ta commande est en route',
            'method' => 'Livraison : :method',
            'tracking_number' => 'Numéro de suivi : **:number**',
            'track' => 'Suivre la commande',
        ],
        'invoice_available' => [
            'title' => 'Ta facture est prête',
            'button' => 'Télécharger la facture',
        ],
        'shipping_switch' => [
            'subject' => 'Commande :number : la recevoir par CTT',
            'title' => 'Recevez votre commande par CTT',
            'intro' => 'Nous n\'avons pas pu convenir de la remise en main propre de votre commande :number. Vous pouvez la recevoir par CTT en payant les frais d\'envoi : :amount.',
            'button' => 'Payer :amount et la recevoir par CTT',
            'outro' => 'Si vous préférez attendre, vous n\'avez rien à faire.',
        ],
        'multibanco_expiring' => [
            'title' => 'La référence Multibanco expire bientôt',
            'warning' => 'Si la référence expire sans paiement, la commande est annulée. Si tu as déjà payé, ignore cet e-mail.',
        ],
    ],

    'automations' => [
        'abandoned_cart' => [
            'title' => 'Ton panier a été gardé',
        ],
        'abandoned_payment' => [
            'title' => 'Un achat est resté en suspens',
        ],
        'browse_abandonment' => [
            'title' => 'Les pièces que tu as regardées',
            'button' => 'Voir dans la boutique',
            'from_price' => 'à partir de :price',
        ],
        'back_in_stock' => [
            'title' => 'De retour en stock',
            'button' => 'Voir la pièce',
            'why' => 'Tu reçois cet e-mail parce que tu as demandé cette alerte. Nous ne t’écrirons plus au sujet de cette pièce.',
        ],
        'care_tips' => [
            'title' => 'Pour que ta pièce dure',
        ],
        'newsletter_welcome' => [
            'best_sellers' => 'Les plus demandées',
            'products' => 'Des pièces de la boutique',
            'story' => 'Notre histoire',
        ],
        'review_request' => [
            'title' => 'Dis-nous ce que tu en as pensé',
            'button' => 'Donner mon avis',
            'reply' => 'Il suffit de répondre à cet e-mail.',
        ],
        'win_back' => [
            'title' => 'Du nouveau dans la boutique',
        ],
        'first_order_anniversary' => [
            'title' => 'Merci de rester avec nous',
            'years' => 'un an|:count ans',
        ],
    ],

    'opt_out' => [
        'marketing_why' => 'Tu reçois cet e-mail parce que tu as accepté de recevoir nos nouveautés.',
        'marketing_with_preferences' => '[Choisir les thèmes](:preferences) ou, si tu ne veux plus recevoir ce type d’e-mails, [désinscris-toi ici](:opt_out).',
        'marketing' => 'Si tu ne veux plus recevoir ce type d’e-mails, [désinscris-toi ici](:opt_out).',
        'customer' => 'Tu reçois cet e-mail parce que tu as acheté dans la boutique. Si tu ne veux plus recevoir ce type d’e-mails, [désinscris-toi ici](:opt_out).',
        'offers' => 'Tu reçois cet e-mail parce que tu as acheté dans la boutique. Si tu ne veux plus recevoir d’offres, [arrête de les recevoir ici](:opt_out).',
        'reminder' => 'Tu reçois cet email parce que, en finalisant une commande dans la boutique, tu as coché la case pour recevoir des rappels d\'achat, et cette commande n\'a pas été terminée. C\'est le seul rappel pour cet achat. [Je ne veux plus de rappels](:opt_out).',
    ],

    'login_link' => [
        'subject' => 'Choisis ton mot de passe :brand',
        'title' => 'Choisir un nouveau mot de passe',
        'intro' => 'Tu as demandé à choisir un nouveau mot de passe pour ton compte :brand. Clique sur le bouton et choisis-le sur la page qui s’ouvre.',
        'button' => 'Choisir mon mot de passe',
        'validity' => 'Le lien est valable 20 minutes et ne fonctionne qu’une fois. Ne le partage pas.',
        'not_you' => 'Si ce n’est pas toi qui l’as demandé, ignore cet e-mail. Ton mot de passe ne change pas.',
    ],

    'password_setup' => [
        'subject' => 'Ton compte :brand a maintenant un mot de passe',
        'title' => 'Choisis ton mot de passe',
        'intro' => 'Chez :brand, on se connecte maintenant avec son e-mail et un mot de passe, au lieu du lien par e-mail. Ton compte reste le même, avec tes commandes et tes adresses : il te suffit de choisir un mot de passe.',
        'button' => 'Choisir mon mot de passe',
        'validity' => 'Le lien est valable 7 jours et ne fonctionne qu’une fois. Ne le partage pas. Ensuite, utilise « J’ai oublié mon mot de passe » sur la page de connexion.',
        'not_you' => 'Si tu n’as pas de compte :brand, ignore cet e-mail.',
    ],

    'registration' => [
        'subject' => 'Confirme ton compte :brand',
        'title' => 'Confirme ton compte',
        'intro' => 'Tu as créé un compte chez :brand. Clique sur le bouton et, sur la page qui s’ouvre, écris le mot de passe que tu as choisi pour l’activer.',
        'button' => 'Confirmer mon compte',
        'validity' => 'Le lien est valable 24 heures et ne fonctionne qu’une fois.',
        'not_you' => 'Si ce n’est pas toi qui as créé ce compte, ignore cet e-mail. Sans confirmation, le compte reste inactif.',
    ],

    'account_exists' => [
        'subject' => 'Tu as déjà un compte :brand',
        'title' => 'Tu as déjà un compte',
        'intro' => 'Quelqu’un (peut-être toi) a essayé de créer un compte :brand avec cet e-mail, mais il en a déjà un. Nous n’avons rien changé.',
        'button' => 'Me connecter',
        'recover' => 'Tu ne te souviens plus du mot de passe ? [Choisis-en un nouveau](:url).',
        'not_you' => 'Si ce n’était pas toi, ignore cet e-mail.',
    ],

    'newsletter' => [
        'confirm' => [
            'title' => 'Confirme ton inscription',
            'button' => 'Confirmer l’inscription',
            'validity' => 'Le lien est valable 7 jours. Si ce n’est pas toi, ignore cet e-mail : sans confirmation, tu ne recevras rien.',
        ],
        'invite' => [
            'title' => 'La boutique est ouverte',
            'button' => 'Je veux recevoir la newsletter',
            'validity' => 'Sans ce clic, nous ne t’enverrons plus rien. Le lien est valable 7 jours.',
        ],
        'issue' => [
            'marketing' => 'Tu reçois cet e-mail parce que tu as accepté de recevoir nos nouveautés. [Choisir les thèmes](:preferences) ou, si tu ne veux plus en recevoir, [désinscris-toi ici](:unsubscribe).',
            'customer' => 'Tu reçois cet e-mail parce que tu es client de la boutique. Si tu ne veux plus recevoir d’offres, [désinscris-toi ici](:unsubscribe).',
            'transactional' => 'Tu reçois cet e-mail parce que tu as une commande en cours dans la boutique.',
            'text_preferences' => 'Choisir les thèmes : :url',
            'text_unsubscribe' => 'Tu ne veux plus en recevoir ? Désinscris-toi ici : :url',
            'text_offers' => 'Tu ne veux plus recevoir d’offres ? Désinscris-toi ici : :url',
            'coupon_until' => 'Valable jusqu’au :date',
            'coupon_no_expiry' => 'Sans date d’expiration',
            'coupon_line' => 'Code : :code (:validity)',
            'coupon_line_until' => 'valable jusqu’au :date',
            'coupon_line_no_expiry' => 'sans date d’expiration',
            'from' => 'à partir de :amount',
        ],
    ],

    'promo' => [
        'worth' => 'Tu as **:value** de réduction, à ces conditions :',
        'min_subtotal' => 'pour un achat à partir de :amount ;',
        'valid_until' => 'valable jusqu’au :date ;',
        'single_use' => 'ne fonctionne qu’avec cet e-mail et qu’une seule fois ;',
        'no_stacking' => 'non cumulable avec d’autres codes.',
        'repeat' => [
            'title' => 'Merci pour ton achat',
        ],
        'repeat_reminder' => [
            'title' => 'Ton code expire bientôt',
            'worth' => 'Tu as **:value** de réduction jusqu’au :date. Il ne fonctionne qu’avec cet e-mail et qu’une seule fois.',
        ],
        'welcome' => [
            'title' => 'Bienvenue chez 12studio',
        ],
    ],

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
        'invoice_available' => [
            'subject' => 'La facture de la commande {{encomenda}}',
            'intro' => 'Bonjour {{nome}}, la facture de la commande **{{encomenda}}** est prête.',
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
        'browse_abandonment' => [
            'subject' => 'Tu y penses encore ?',
            'intro' => 'Bonjour {{nome}}, nous avons vu que tu regardais ces pièces. Elles sont là pour quand tu voudras revenir.',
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
            'intro' => 'Bonjour {{nome}}, ta dernière visite chez {{marca}} remonte à quelque temps. Entre-temps, de nouvelles pièces sont arrivées dans la boutique.',
            'outro' => "Merci,\n{{marca}}",
        ],
        'first_order_anniversary' => [
            'subject' => 'Il y a {{anos}} aujourd’hui, tu passais ta première commande',
            'intro' => 'Bonjour {{nome}}, il y a {{anos}}, tu choisissais {{marca}} pour la première fois. Merci de rester avec nous.',
            'outro' => 'Découvre les nouveautés de la boutique.',
        ],
        'back_in_stock' => [
            'subject' => 'De retour : {{produto}}',
            'intro' => 'Tu nous as demandé de te prévenir : **{{produto}}** est de nouveau disponible chez {{marca}}.',
            'outro' => "Merci,\n{{marca}}",
        ],
        'repeat_offer' => [
            'subject' => 'Merci pour ton achat : {{valor}} de réduction sur le prochain',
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
