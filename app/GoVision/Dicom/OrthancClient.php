<?php

namespace App\GoVision\Dicom;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

// Cliente mínimo do Orthanc privado (sem porta publicada; só a rede do experimento).
// Guarda o DICOM original e gera a imagem de exibição; o GO Vision continua dono do caso.
final class OrthancClient
{
    public function __construct(private readonly string $url, private readonly string $user, private readonly string $password, private readonly int $timeout) {}

    public static function fromConfig(): self
    {
        $c = config('govision.dicom');
        $file = (string) ($c['password_file'] ?? '');
        $pass = $file !== '' && is_readable($file) ? trim((string) file_get_contents($file)) : '';

        return new self(rtrim((string) $c['url'], '/'), (string) $c['user'], $pass, (int) $c['timeout']);
    }

    private function http()
    {
        return Http::withBasicAuth($this->user, $this->password)->timeout($this->timeout)->connectTimeout(5);
    }

    /** @return string id da instância no Orthanc */
    public function store(string $bytes): string
    {
        $r = $this->call(fn () => $this->http()->withBody($bytes, 'application/dicom')->post($this->url.'/instances'));
        $id = $r->json('ID');
        if (! is_string($id) || ! preg_match('/^[a-f0-9-]{20,64}$/D', $id)) {
            throw new DicomRejected('DICOM_STORE_UNAVAILABLE');
        }

        return $id;
    }

    public function tags(string $id): array
    {
        $tags = $this->call(fn () => $this->http()->get($this->url.'/instances/'.$id.'/simplified-tags'))->json();

        return is_array($tags) ? $tags : [];
    }

    public function preview(string $id): string
    {
        return $this->call(fn () => $this->http()->accept('image/png')->get($this->url.'/instances/'.$id.'/preview'))->body();
    }

    private function call(callable $fn)
    {
        try {
            $r = $fn();
        } catch (ConnectionException) {
            throw new DicomRejected('DICOM_STORE_UNAVAILABLE');
        }
        if ($r->status() === 400) {
            throw new DicomRejected('DICOM_UNREADABLE');
        }
        if (! $r->successful()) {
            throw new DicomRejected('DICOM_STORE_UNAVAILABLE');
        }

        return $r;
    }
}
