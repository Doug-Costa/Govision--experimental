<?php

// Vitrine do DentalGO dentro do demonstrador (/future-project): cópia de
// interface, não o sistema. Retrato da home pública de 03/12/2026: imagens e
// links apontam para o próprio portal (mesmo domínio), então capas e banners
// carregam ao vivo e os cliques abrem a página real. Para atualizar, gere de
// novo a partir da home pública; nada aqui é dado de cliente.
return [
    // Vazio = mesmo domínio (produção). Em desenvolvimento: https://www.dentalgo.com.br
    'origin' => rtrim((string) env('GOVISION_PORTAL_ORIGIN', ''), '/'),
    'logo' => '/facelift2/img/logo-escura.png',
    'icons' => '/facelift2/icons/',
    'links' => [
        'gointelligence' => '/gointelligence',
        'gotalks' => '/gotalks',
        'studyclub' => '/studyclub',
        'scholar' => '/school',
        'canais' => '/facelift25/canais',
        'minhaconta' => '/minhaconta',
        'faleconosco' => 'https://wa.me/554430339812',
    ],
    'banners' => [
        ['title' => '', 'link' => '/facelift25/revista/1164/Endodontics-2026-v16n2/2', 'image' => '/facelift2/img/Banner-endodonticsv16n2.webp'],
        ['title' => '', 'link' => '/facelift25/revista/1173/Periodontology-2026-v36n3/50', 'image' => '/facelift2/img/Banner-periodontologyv36n3.webp'],
        ['title' => '', 'link' => '/facelift25/revista/1172/Clinical-2026-v25n04/5', 'image' => '/facelift2/img/Banner-clinicalv25n4.webp'],
        ['title' => '', 'link' => '/facelift25/revista/1162/Est%C3%A9tica-%7C-JCDR-2026-v23n2/4', 'image' => '/facelift2/img/Banner-esteticav23n2.webp'],
    ],
    'novidades' => [
        ['title' => 'Clinical 2026 v25n04', 'link' => '/facelift25/revista/1172/Clinical-2026-v25n04/5', 'image' => '/midia/capas/26da2cd2cbfecfeee38dcbea944259dec432a0c32b41fdd76e7683a8db214251'],
        ['title' => 'Journal 2026 v31n5', 'link' => '/facelift25/revista/1176/Journal-2026-v31n5/6', 'image' => '/midia/capas/6ab76d0b167e3240cc6d9e68c9fe21eea09c9da448a5e06a5fde1d09f1cf04c0'],
        ['title' => 'Orofacial Harmony 2026 v4n1', 'link' => '/facelift25/revista/1175/Orofacial-Harmony-2026-v4n1/67', 'image' => '/midia/capas/e181d093f0863e0bc1968e0640d7808d85d97e07e49bf9dd661ad7b8309b6b3c'],
        ['title' => 'Estética · JCDR 2026 v23n2', 'link' => '/facelift25/revista/1162/Estética-|-JCDR-2026-v23n2/4', 'image' => '/midia/capas/b8b662bd72ac5aa56d1f8c3efec065701f6fd652ad568b2d0709afbb023e91e3'],
        ['title' => 'JBCOMS 2026 V12N3', 'link' => '/facelift25/revista/1170/JBCOMS-2026-V12N3/1', 'image' => '/midia/capas/bcdce9e8ff7b5d0eaa89667645a67b3771b93d70f6b9d05ec20694c251ac84fb'],
        ['title' => 'Endodontics 2026 v16n2', 'link' => '/facelift25/revista/1164/Endodontics-2026-v16n2/2', 'image' => '/midia/capas/a74ebf82202973c644d4b67443fba489008521414aa0ba501f61dbf9b040316b'],
        ['title' => 'Periodontology 2026 v36n3', 'link' => '/facelift25/revista/1173/Periodontology-2026-v36n3/50', 'image' => '/midia/capas/ab6d5d05308030350fa6ef159e6121f2b45affae15f83f09d437dcbad34c664f'],
    ],
    'videos' => [
        ['title' => 'Planejamento Estratégico: A Base para o Crescimento do Seu Consultório', 'link' => '/facelift25/video/681/Planejamento-Estratégico:-A-Base-para-o-Crescimento-do-Seu-Consultório/16216', 'image' => '/midia/video-capas/16216/d660b1da9374e891746323ca7155c3ca'],
        ['title' => 'Apneia Obstrutiva do Sono', 'link' => '/facelift25/video/681/Apneia-Obstrutiva-do-Sono/16120', 'image' => '/midia/video-capas/16120/47d982025ac6a7294c6d1658a87e0056'],
        ['title' => 'Acupuntura na Odontologia, pseudociência ou grande aliada?', 'link' => '/facelift25/video/681/Acupuntura-na-Odontologia,-pseudociência-ou-grande-aliada?/16056', 'image' => '/midia/video-capas/16056/291298b88f1088835cd7ad81fd37855e'],
        ['title' => 'Terapias Articulares Minimamente Invasivas', 'link' => '/facelift25/video/681/Terapias-Articulares-Minimamente Invasivas/15985', 'image' => '/midia/video-capas/15985/59aeed02337218e737770260d577e4b3'],
        ['title' => 'Orthológica Soluções Ortodônticas Lógicas', 'link' => '/facelift25/video/681/Orthológica---Soluções-Ortodônticas Lógicas/15836', 'image' => '/midia/video-capas/15836/6517a53ac2b57d13673de23fcb7be189'],
        ['title' => 'Mordidas abertas podem ser assustadoras', 'link' => '/facelift25/video/681/Mordidas-abertas-podem-ser-assustadoras/15753', 'image' => '/midia/video-capas/15753/770d461c2926ca040019b24b3f4ba9ab'],
        ['title' => 'Efeito das dobras sobre acabamento e finalização ortodônticas', 'link' => '/facelift25/video/681/Efeito-das-dobras-sobre-acabamento-e-finalização ortodônticas/15735', 'image' => '/midia/item-capas/15735/35b548ad47be023147b6e168d1030f38'],
        ['title' => 'Mordida Aberta Anterior', 'link' => '/facelift25/video/681/Mordida-Aberta-Anterior/15703', 'image' => '/midia/item-capas/15703/07f3a930114733991222d53b37a9d011'],
    ],
    'livros' => [
        ['title' => 'OSSOS MAXILARES NA SAÚDE E NAS DOENÇAS(DEMONSTRAÇÃO)', 'link' => '/facelift25/livro/872/OSSOS-MAXILARES-NA-SAÚDE-E-NAS-DOENÇAS(DEMONSTRAÇÃO)', 'image' => '/midia/capas/f8f423f19fabea0ae5a3328fac59ce3e2c81834a2bb0c85916ea562965d260da'],
        ['title' => 'Test Drive Estética', 'link' => '/facelift25/livro/819/Test-Drive-Estética', 'image' => '/midia/capas/94dcef8a6a3cffdcd3a67eedf1515d92ae7eb564e7525e6dbf7eed7130f4337d'],
        ['title' => '13º Congresso Internacional ABOR 1', 'link' => '/facelift25/livro/687/13º-Congresso-Internacional-ABOR-1', 'image' => '/midia/capas/94da6b44461b5d94dec1dbbaaab4169443dc846a1ea5c5718358acd6cf5904e7'],
        ['title' => 'ABOR: 25 anos de união e defesa da Ortodontia brasileira', 'link' => '/facelift25/livro/3/ABOR:-25-anos-de-união-e-defesa-da-Ortodontia-brasileira', 'image' => '/midia/capas/cdce617f0ea6b58f49268bc8c8ae57c55c0d9bf02151bc7695d1d312c7552472'],
    ],
    'revistas' => [
        ['title' => '', 'link' => '/facelift25/colecao/5', 'image' => '/midia/capas/26da2cd2cbfecfeee38dcbea944259dec432a0c32b41fdd76e7683a8db214251'],
        ['title' => '', 'link' => '/facelift25/colecao/6', 'image' => '/midia/capas/6ab76d0b167e3240cc6d9e68c9fe21eea09c9da448a5e06a5fde1d09f1cf04c0'],
        ['title' => '', 'link' => '/facelift25/colecao/4', 'image' => '/midia/capas/b8b662bd72ac5aa56d1f8c3efec065701f6fd652ad568b2d0709afbb023e91e3'],
        ['title' => '', 'link' => '/facelift25/colecao/1', 'image' => '/midia/capas/bcdce9e8ff7b5d0eaa89667645a67b3771b93d70f6b9d05ec20694c251ac84fb'],
        ['title' => '', 'link' => '/facelift25/colecao/2', 'image' => '/midia/capas/a74ebf82202973c644d4b67443fba489008521414aa0ba501f61dbf9b040316b'],
        ['title' => '', 'link' => '/facelift25/colecao/67', 'image' => '/midia/capas/e181d093f0863e0bc1968e0640d7808d85d97e07e49bf9dd661ad7b8309b6b3c'],
        ['title' => '', 'link' => '/facelift25/colecao/50', 'image' => '/midia/capas/ab6d5d05308030350fa6ef159e6121f2b45affae15f83f09d437dcbad34c664f'],
        ['title' => '', 'link' => '/facelift25/colecao/79', 'image' => '/midia/capas/978946f9eabe58d4acbc725276655c8cff02e64b84d4dc569642bcb68fa5bfcd'],
        ['title' => '', 'link' => '/facelift25/colecao/80', 'image' => '/midia/capas/030ea4b64256cdc3369c54d1ce37689a10326411e3abfc0dbb164d68609cab68'],
    ],
];
