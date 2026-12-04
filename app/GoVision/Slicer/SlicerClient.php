<?php

namespace App\GoVision\Slicer;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

// Cliente do executor do 3D Slicer (contêiner govision-slicer, sem porta publicada).
final class SlicerClient
{
    public function __construct(private readonly string $url, private readonly string $token, private readonly int $timeout) {}

    public static function fromConfig(): self
    {
        $c = config('govision.slicer');
        $file = (string) ($c['token_file'] ?? '');
        $token = $file !== '' && is_readable($file) ? trim((string) file_get_contents($file)) : '';

        return new self(rtrim((string) $c['url'], '/'), $token, (int) $c['timeout']);
    }

    private function http()
    {
        return Http::withToken($this->token)->acceptJson()->timeout($this->timeout)->connectTimeout(5);
    }

    /** @param resource|string $file */
    public function submit(string $kind, array $params, $file, string $filename): string
    {
        $r = $this->call(fn () => $this->http()->attach('file', $file, $filename)->post($this->url.'/jobs', ['kind' => $kind, 'params' => json_encode((object) $params)]));
        $id = $r->json('id');
        if (! is_string($id) || ! preg_match('/^[0-9a-f]{32}$/D', $id)) {
            throw new SlicerUnavailable('resposta inválida');
        }

        return $id;
    }

    public function status(string $id): array
    {
        return (array) $this->call(fn () => $this->http()->get($this->url.'/jobs/'.$id))->json();
    }

    public function file(string $id, string $name): string
    {
        return $this->call(fn () => $this->http()->accept('*/*')->get($this->url.'/jobs/'.$id.'/files/'.$name))->body();
    }

    public function health(): array
    {
        return (array) $this->call(fn () => $this->http()->get($this->url.'/health'))->json();
    }

    private function call(callable $fn)
    {
        try {
            $r = $fn();
        } catch (ConnectionException) {
            throw new SlicerUnavailable('sem conexão com o executor');
        }
        if ($r->status() === 422) {
            throw new SlicerRejected((string) ($r->json('detail') ?? 'entrada recusada'));
        }
        if (! $r->successful()) {
            throw new SlicerUnavailable('executor respondeu '.$r->status());
        }

        return $r;
    }
}
