<?php

namespace App\GoVision;

// Remove identificadores das observações antes de enviá-las ao provedor (§1.5):
// e-mails, sequências longas de dígitos (CPF/telefone), URLs e o nome do paciente.
final class NotesSanitizer
{
    public static function clean(string $notes, ?string $patientName = null): string
    {
        $s = preg_replace('/[^\s@]+@[^\s@]+/u', '[removido]', $notes);
        $s = preg_replace('#https?://\S+#iu', '[removido]', $s);
        $s = preg_replace('/(?:\d[\s.\-\/()]*){8,}/u', '[removido]', $s);
        if ($patientName) {
            foreach (preg_split('/\s+/u', trim($patientName)) as $part) {
                if (mb_strlen($part) >= 3) {
                    $s = preg_replace('/\b'.preg_quote($part, '/').'\b/iu', '[paciente]', $s);
                }
            }
        }

        return trim(mb_substr((string) $s, 0, 2000));
    }
}
