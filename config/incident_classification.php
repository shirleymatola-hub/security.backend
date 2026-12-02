<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Classificação automática de ocorrências
    |--------------------------------------------------------------------------
    |
    | As regras usam exclusivamente os slugs existentes na tabela categories.
    | Os valores representam critérios heurísticos de correspondência, não
    | probabilidades estatisticamente validadas.
    |
    */

    'min_confidence' => 0.72,
    'min_margin' => 0.18,
    'confidence_divisor' => 5.0,
    'negation_window' => 4,
    'max_description_length' => 5000,

    'negations' => [
        'nao',
        'nunca',
        'jamais',
        'sem',
        'nenhum',
        'nenhuma',
        'nem',
    ],

    'generic_terms' => [
        'ajuda',
        'algo',
        'caso',
        'coisa',
        'ocorrencia',
        'problema',
        'situacao',
        'urgente',
    ],

    'categories' => [
        'roubo' => [
            'terms' => [
                ['term' => 'roubo', 'weight' => 5.0],
                ['term' => 'roubado', 'weight' => 4.0],
                ['term' => 'roubada', 'weight' => 4.0],
                ['term' => 'roubaram', 'weight' => 4.0],
                ['term' => 'assalto', 'weight' => 5.0],
                ['term' => 'assaltado', 'weight' => 4.0],
                ['term' => 'assaltada', 'weight' => 4.0],
                ['term' => 'assaltaram', 'weight' => 4.0],
                ['term' => 'a mao armada', 'weight' => 2.5],
                ['term' => 'mediante ameaca', 'weight' => 2.5],
                ['term' => 'com violencia', 'weight' => 1.5],
            ],
            'negative_terms' => [
                ['term' => 'sem violencia', 'weight' => 2.5],
                ['term' => 'sem ameaca', 'weight' => 2.0],
                ['term' => 'nao foi roubo', 'weight' => 3.0],
            ],
        ],

        'furto' => [
            'terms' => [
                ['term' => 'furto', 'weight' => 5.0],
                ['term' => 'furtado', 'weight' => 4.0],
                ['term' => 'furtada', 'weight' => 4.0],
                ['term' => 'furtaram', 'weight' => 4.0],
                ['term' => 'subtraido', 'weight' => 3.0],
                ['term' => 'subtraida', 'weight' => 3.0],
                ['term' => 'subtracao', 'weight' => 2.0],
                ['term' => 'apropriacao indevida', 'weight' => 3.0],
                ['term' => 'sem violencia', 'weight' => 1.5],
                ['term' => 'sem ameaca', 'weight' => 1.5],
            ],
            'negative_terms' => [
                ['term' => 'com violencia', 'weight' => 2.5],
                ['term' => 'mediante ameaca', 'weight' => 2.5],
                ['term' => 'a mao armada', 'weight' => 2.5],
            ],
        ],

        'violencia-domestica' => [
            'terms' => [
                ['term' => 'violencia domestica', 'weight' => 5.0],
                ['term' => 'violencia no ambiente familiar', 'weight' => 5.0],
                ['term' => 'violencia familiar', 'weight' => 4.5],
                ['term' => 'agressao em casa', 'weight' => 4.0],
                ['term' => 'agressao domestica', 'weight' => 5.0],
                ['term' => 'marido', 'weight' => 2.0],
                ['term' => 'esposa', 'weight' => 2.0],
                ['term' => 'companheiro', 'weight' => 2.0],
                ['term' => 'companheira', 'weight' => 2.0],
                ['term' => 'ambiente familiar', 'weight' => 3.0],
            ],
            'negative_terms' => [],
        ],

        'acidente-de-viacao' => [
            'terms' => [
                ['term' => 'acidente de viacao', 'weight' => 5.0],
                ['term' => 'acidente', 'weight' => 4.5],
                ['term' => 'colisao', 'weight' => 5.0],
                ['term' => 'colidiram', 'weight' => 4.0],
                ['term' => 'atropelamento', 'weight' => 5.0],
                ['term' => 'atropelado', 'weight' => 4.0],
                ['term' => 'atropelada', 'weight' => 4.0],
                ['term' => 'capotamento', 'weight' => 4.0],
                ['term' => 'capotou', 'weight' => 3.5],
            ],
            'negative_terms' => [],
        ],

        'incendio' => [
            'terms' => [
                ['term' => 'incendio', 'weight' => 5.0],
                ['term' => 'fogo', 'weight' => 4.0],
                ['term' => 'queimou', 'weight' => 3.0],
                ['term' => 'queimada', 'weight' => 3.0],
                ['term' => 'chamas', 'weight' => 3.0],
                ['term' => 'bombeiros', 'weight' => 2.0],
                ['term' => 'fumaca', 'weight' => 1.5],
            ],
            'negative_terms' => [
                ['term' => 'sem fogo', 'weight' => 2.0],
            ],
        ],

        'vandalismo' => [
            'terms' => [
                ['term' => 'vandalismo', 'weight' => 5.0],
                ['term' => 'pichacao', 'weight' => 5.0],
                ['term' => 'picharam', 'weight' => 4.0],
                ['term' => 'danificaram', 'weight' => 3.0],
                ['term' => 'partiram', 'weight' => 3.0],
                ['term' => 'destruiram', 'weight' => 3.0],
                ['term' => 'depredacao', 'weight' => 4.0],
            ],
            'negative_terms' => [],
        ],

        'perturbacao-ordem-publica' => [
            'terms' => [
                ['term' => 'perturbacao da ordem publica', 'weight' => 5.0],
                ['term' => 'perturbacao', 'weight' => 4.5],
                ['term' => 'barulho', 'weight' => 4.5],
                ['term' => 'musica alta', 'weight' => 5.0],
                ['term' => 'som alto', 'weight' => 4.0],
                ['term' => 'volume excessivo', 'weight' => 4.0],
                ['term' => 'algazarra', 'weight' => 3.0],
                ['term' => 'ordem publica', 'weight' => 3.0],
            ],
            'negative_terms' => [],
        ],

        'pessoa-desaparecida' => [
            'terms' => [
                ['term' => 'pessoa desaparecida', 'weight' => 5.0],
                ['term' => 'desapareceu', 'weight' => 5.0],
                ['term' => 'desaparecido', 'weight' => 4.0],
                ['term' => 'desaparecida', 'weight' => 4.0],
                ['term' => 'nao regressou', 'weight' => 4.0],
                ['term' => 'nao voltou para casa', 'weight' => 3.0],
                ['term' => 'sem noticias', 'weight' => 2.0],
            ],
            'negative_terms' => [],
        ],

        'desastre-natural' => [
            'terms' => [
                ['term' => 'desastre natural', 'weight' => 5.0],
                ['term' => 'inundacao', 'weight' => 5.0],
                ['term' => 'inundacoes', 'weight' => 5.0],
                ['term' => 'chuva forte', 'weight' => 4.0],
                ['term' => 'deslizamento', 'weight' => 4.0],
                ['term' => 'tempestade', 'weight' => 4.0],
                ['term' => 'ciclone', 'weight' => 4.0],
                ['term' => 'terremoto', 'weight' => 4.0],
            ],
            'negative_terms' => [],
        ],

        'fraude' => [
            'terms' => [
                ['term' => 'fraude', 'weight' => 5.0],
                ['term' => 'burla', 'weight' => 5.0],
                ['term' => 'golpe', 'weight' => 4.0],
                ['term' => 'conta fraudulenta', 'weight' => 4.0],
                ['term' => 'cartao clonado', 'weight' => 4.0],
                ['term' => 'transferiu dinheiro', 'weight' => 3.0],
                ['term' => 'phishing', 'weight' => 3.0],
                ['term' => 'engano', 'weight' => 1.5],
            ],
            'negative_terms' => [],
        ],

        'agressao-fisica' => [
            'terms' => [
                ['term' => 'agressao fisica', 'weight' => 5.0],
                ['term' => 'espancado', 'weight' => 5.0],
                ['term' => 'espancada', 'weight' => 5.0],
                ['term' => 'socos', 'weight' => 4.0],
                ['term' => 'bateram', 'weight' => 3.5],
                ['term' => 'agredido', 'weight' => 4.0],
                ['term' => 'agredida', 'weight' => 4.0],
                ['term' => 'agressao', 'weight' => 2.5],
                ['term' => 'ferimentos', 'weight' => 2.0],
            ],
            'negative_terms' => [],
        ],

        'homicidio' => [
            'terms' => [
                ['term' => 'homicidio', 'weight' => 5.0],
                ['term' => 'tentativa de homicidio', 'weight' => 5.0],
                ['term' => 'assassinato', 'weight' => 5.0],
                ['term' => 'assassinado', 'weight' => 5.0],
                ['term' => 'assassinada', 'weight' => 5.0],
                ['term' => 'mataram', 'weight' => 4.0],
                ['term' => 'cadaver', 'weight' => 4.0],
                ['term' => 'morto', 'weight' => 3.0],
                ['term' => 'morte', 'weight' => 2.0],
            ],
            'negative_terms' => [],
        ],

        'trafico-de-drogas' => [
            'terms' => [
                ['term' => 'trafico de drogas', 'weight' => 5.0],
                ['term' => 'venda de droga', 'weight' => 5.0],
                ['term' => 'estupefacientes', 'weight' => 5.0],
                ['term' => 'traficante', 'weight' => 4.0],
                ['term' => 'drogas', 'weight' => 4.0],
                ['term' => 'droga', 'weight' => 4.0],
                ['term' => 'cocaina', 'weight' => 3.0],
                ['term' => 'heroina', 'weight' => 3.0],
                ['term' => 'maconha', 'weight' => 3.0],
            ],
            'negative_terms' => [
                ['term' => 'sem droga', 'weight' => 2.0],
            ],
        ],

        'violacao' => [
            'terms' => [
                ['term' => 'violacao sexual', 'weight' => 5.0],
                ['term' => 'crime sexual', 'weight' => 5.0],
                ['term' => 'abuso sexual', 'weight' => 4.0],
                ['term' => 'estupro', 'weight' => 5.0],
                ['term' => 'violacao', 'weight' => 4.5],
                ['term' => 'violou', 'weight' => 3.0],
            ],
            'negative_terms' => [
                ['term' => 'violacao de domicilio', 'weight' => 5.0],
                ['term' => 'violacao de correspondencia', 'weight' => 3.0],
            ],
        ],

        'outro' => [
            'terms' => [],
            'negative_terms' => [],
        ],
    ],
];
