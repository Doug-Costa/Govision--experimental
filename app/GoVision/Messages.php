<?php

namespace App\GoVision;

// Tabela de mensagens da aplicação (contrato §3). O texto do provedor nunca
// controla o que é exibido: só o código validado escolhe a mensagem.
final class Messages
{
    public const REPLACE = 'replace';
    public const RESEND = 'resend';
    public const RETRY_ANALYSIS = 'retry_analysis';
    public const RETRY_EVIDENCE = 'retry_evidence';
    public const VIEW_CASE = 'view_case';

    private const TABLE = [
        'UPLOAD_UNSUPPORTED_FORMAT' => ['Formato incompatível. Envie uma radiografia em JPG, PNG ou WebP.', self::REPLACE],
        'UPLOAD_TOO_LARGE' => ['O arquivo excede o limite de envio. Confira o tamanho permitido.', self::REPLACE],
        'UPLOAD_DIMENSIONS_TOO_LARGE' => ['A resolução excede o limite do demonstrador. Exporte a imagem em uma resolução menor.', self::REPLACE],
        'UPLOAD_UNREADABLE' => ['Não foi possível abrir a imagem. Verifique o arquivo e envie novamente.', self::REPLACE],
        'DICOM_NOT_PART10' => ['Arquivo DICOM sem o cabeçalho padrão (Part 10). Exporte o exame como DICOM padrão.', self::REPLACE],
        'DICOM_UNREADABLE' => ['Não foi possível ler este arquivo DICOM. Verifique o arquivo e envie novamente.', self::REPLACE],
        'DICOM_UNSUPPORTED_SYNTAX' => ['A codificação deste DICOM não é suportada. Exporte em sintaxe padrão (little endian).', self::REPLACE],
        'DICOM_NOT_IMAGE' => ['Este DICOM não contém uma imagem 2D compatível.', self::REPLACE],
        'DICOM_MULTIFRAME' => ['DICOM com vários quadros (tomografia, vídeo) ainda não é aceito nesta etapa. Envie uma imagem 2D.', self::REPLACE],
        'DICOM_TOO_LARGE' => ['O DICOM excede o limite de envio desta etapa.', self::REPLACE],
        'DICOM_DISABLED' => ['O recebimento de DICOM não está habilitado neste ambiente.', self::REPLACE],
        'DICOM_STORE_UNAVAILABLE' => ['O arquivo de imagens DICOM está indisponível agora. Tente novamente em instantes.', self::RESEND],
        'DICOM_PREVIEW_FAILED' => ['O DICOM foi recebido, mas não foi possível gerar a imagem de exibição.', self::REPLACE],
        'UPLOAD_CONFLICT' => ['Este envio já foi registrado com outro arquivo. Selecione a imagem novamente para um novo envio.', self::RESEND],
        'UPLOAD_INTERRUPTED' => ['O envio foi interrompido. Tente enviar a imagem novamente.', self::RESEND],
        'NOT_RADIOGRAPH' => ['Essa imagem não corresponde ao padrão de uma radiografia. Por gentileza, faça upload de uma radiografia panorâmica odontológica.', self::REPLACE],
        'WRONG_MODALITY' => ['Este fluxo recebe radiografias panorâmicas odontológicas. Envie o exame panorâmico do paciente.', self::REPLACE],
        'INSUFFICIENT_QUALITY' => ['A qualidade desta imagem não permite uma revisão confiável. Envie a imagem original ou uma cópia mais nítida e completa.', self::REPLACE],
        'UNDETERMINED_INPUT' => ['Não foi possível identificar o tipo ou a qualidade do exame. Confira o arquivo e tente outra imagem.', self::REPLACE],
        'ANALYSIS_UNAVAILABLE' => ['Não foi possível concluir a análise agora. O exame foi salvo.', self::RETRY_ANALYSIS],
        'ANALYSIS_INVALID_OUTPUT' => ['A análise ficou incompleta. Tente novamente.', self::RETRY_ANALYSIS],
        'EVIDENCE_UNAVAILABLE' => ['A leitura visual está disponível. A busca no acervo pode ser retomada.', self::RETRY_EVIDENCE],
        'NO_RELEVANT_SOURCES' => ['Nenhuma referência pertinente foi localizada para esta consulta.', self::VIEW_CASE],
    ];

    public const REJECTION_CODES = ['NOT_RADIOGRAPH', 'WRONG_MODALITY', 'INSUFFICIENT_QUALITY', 'UNDETERMINED_INPUT'];

    public static function for(string $code): array
    {
        $known = isset(self::TABLE[$code]);
        [$text, $action] = self::TABLE[$known ? $code : 'ANALYSIS_UNAVAILABLE'];

        return ['code' => $known ? $code : 'ANALYSIS_UNAVAILABLE', 'message' => $text, 'action' => $action];
    }
}
