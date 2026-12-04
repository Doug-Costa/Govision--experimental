<?php

// GO Vision: demonstrador de triagem visual de panorâmicas.
// Segredos nunca vêm do .env: a chave do provedor é lida de um arquivo 600
// montado somente no contêiner (GOVISION_PROVIDER_KEY_FILE).

return [
    // Prefixo secreto sob o domínio atual (ex.: "lab-xyz"); vazio em desenvolvimento.
    'path_prefix' => trim((string) env('GOVISION_PATH_PREFIX', ''), '/'),

    'auth' => [
        // local: login de desenvolvimento (somente APP_ENV=local); core: conta DentalGO.
        'driver' => env('GOVISION_AUTH_DRIVER', 'local'),
        // Portão próprio do GO Vision até o Core (só 3 rotas); chave em arquivo.
        'core_url' => env('GOVISION_CORE_URL', 'http://go-vision-core-gate:8080'),
        'gate_key_file' => env('GOVISION_GATE_KEY_FILE'),
        // Reconferência do admin nas leituras (ações que alteram dados: sempre).
        'recheck_seconds' => (int) env('GOVISION_AUTH_RECHECK_SECONDS', 60),
        // Core indisponível: leituras seguem no máximo por este prazo desde a última conferência.
        'offline_grace_seconds' => (int) env('GOVISION_AUTH_OFFLINE_GRACE', 900),
        // Driver core: exige admin === true no perfil. Lista opcional de IDs
        // (separados por vírgula) restringe ainda mais; vazia = todo admin.
        'allowed_person_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('GOVISION_ALLOWED_PERSON_IDS', ''))))),
        'local_user' => ['id' => 1, 'name' => 'Demonstrador local'],
    ],

    'upload' => [
        'max_bytes' => (int) env('GOVISION_UPLOAD_MAX_BYTES', 10 * 1024 * 1024),
        'max_pixels' => (int) env('GOVISION_UPLOAD_MAX_PIXELS', 40_000_000),
        'min_side' => 300,
        'mimes' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],
    ],

    // DICOM (fase 3 do experimento): Orthanc privado guarda o original; a exibição é um PNG derivado.
    'dicom' => [
        'enabled' => (bool) env('GOVISION_DICOM_ENABLED', false),
        'url' => env('GOVISION_ORTHANC_URL', 'http://127.0.0.1:9'),
        'user' => env('GOVISION_ORTHANC_USER', 'govision'),
        'password_file' => env('GOVISION_ORTHANC_PASSWORD_FILE'),
        'timeout' => (int) env('GOVISION_ORTHANC_TIMEOUT', 30),
        // Limitado também pelo upload_max_filesize do PHP do contêiner.
        'max_bytes' => (int) env('GOVISION_DICOM_MAX_BYTES', 12 * 1024 * 1024),
    ],

    // 3D Slicer (fase 4 do experimento): executor em contêiner, só tarefas de lista fechada.
    'slicer' => [
        'enabled' => (bool) env('GOVISION_SLICER_ENABLED', false),
        'url' => env('GOVISION_SLICER_URL', 'http://127.0.0.1:9'),
        'token_file' => env('GOVISION_SLICER_TOKEN_FILE'),
        'timeout' => (int) env('GOVISION_SLICER_TIMEOUT', 60),
        'poll_seconds' => (int) env('GOVISION_SLICER_POLL_SECONDS', 3),
        'max_wait_seconds' => (int) env('GOVISION_SLICER_MAX_WAIT', 1800),
        'max_bytes' => (int) env('GOVISION_VOLUME_MAX_BYTES', 400 * 1024 * 1024),
    ],

    // Cópia de trabalho enviada ao provedor: reencodada (sem EXIF/metadados) e reduzida.
    'working_copy' => [
        'max_side' => (int) env('GOVISION_WORKING_MAX_SIDE', 2048),
        'format' => 'png',
    ],

    'visual' => [
        // fake: fixtures determinísticas; openai: Responses API no servidor.
        'driver' => env('GOVISION_VISUAL_DRIVER', 'fake'),
        'endpoint' => env('GOVISION_VISUAL_ENDPOINT', 'https://api.openai.com/v1/responses'),
        'model' => env('GOVISION_VISUAL_MODEL', 'cx/gpt-6-astra'),
        'key_file' => env('GOVISION_PROVIDER_KEY_FILE'),
        'proxy' => env('GOVISION_PROVIDER_PROXY'),
        'timeout' => (int) env('GOVISION_VISUAL_TIMEOUT', 150),
        'max_response_bytes' => 512 * 1024,
        'image_detail' => 'high',
    ],

    // Fase do caso: consolidação integrada (GPT) antes da busca no acervo.
    // Usa endpoint, chave e proxy do provedor visual; fake = determinística, sem custo.
    'phase' => [
        'driver' => env('GOVISION_PHASE_DRIVER', 'fake'),
        'model' => env('GOVISION_PHASE_MODEL', env('GOVISION_VISUAL_MODEL', 'cx/gpt-6-astra')),
        'timeout' => (int) env('GOVISION_PHASE_TIMEOUT', 180),
        'max_response_bytes' => 1024 * 1024,
    ],

    'evidence' => [
        // fixture: síntese demonstrativa rotulada; v6: POST /govision/evidence (endpoint próprio).
        'driver' => env('GOVISION_EVIDENCE_DRIVER', 'fixture'),
        'v6_url' => env('GOVISION_EVIDENCE_URL', 'http://dentino-api-v4:8001'),
        'key_file' => env('GOVISION_EVIDENCE_KEY_FILE'),
        'max_topics' => 3,
        'max_sources' => 4,
        'timeout' => (int) env('GOVISION_EVIDENCE_TIMEOUT', 240),
        // Links de artigo aceitos (o leitor autorizado do próprio DentalGO).
        'article_hosts' => ['dentalgo.com.br', 'www.dentalgo.com.br'],
    ],

    'demo' => [
        // Panorâmica de exemplo (anônima, autorizada) usada pelo botão "Usar panorâmica de exemplo".
        'sample_image' => env('GOVISION_SAMPLE_IMAGE', resource_path('govision/sample/panoramica-exemplo.webp')),
    ],

    'disk' => 'govision',
];
