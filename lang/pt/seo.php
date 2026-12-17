<?php

/*
| Textos de SEO da montra (App\Store\Seo): o que vai para o <title>, a meta
| description e o Open Graph quando a pagina nao traz os seus. Nunca aparecem
| no corpo da pagina. As mesmas chaves nos quatro idiomas.
*/

return [
    // A pagina inicial sem titulo SEO proprio (o editor deixa-o escrever).
    'home_title' => 'Peças impressas em 3D, feitas em Portugal',
    'home_description' => 'Peças impressas em 3D, feitas em Portugal: decoração, gadgets e peças personalizadas, desenhadas e impressas peça a peça no nosso estúdio.',
    'catalog_description' => 'Todas as peças impressas em 3D da :brand: decoração, gadgets e peças personalizadas, desenhadas e impressas em Portugal.',
    'category_description' => ':category — peças impressas em 3D pela :brand, desenhadas e impressas peça a peça em Portugal.',
    'product_description' => ':product — peça impressa em 3D pela :brand, desenhada e impressa peça a peça em Portugal.',
    // A segunda pagina do catalogo em diante: cada uma tem o seu titulo.
    'page' => 'Página :page',
];
