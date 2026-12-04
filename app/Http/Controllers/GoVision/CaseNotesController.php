<?php

namespace App\Http\Controllers\GoVision;

use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\CaseNoteRevision;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Caso longitudinal, etapa 2: informações clínicas datadas, com autor e revisões imutáveis.
class CaseNotesController extends Controller
{
    use OwnsRecords;

    public function store(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        [$data, $errors] = CaseNoteRevision::normalize($request->only(['category', 'noted_on', 'body']));
        if ($errors) {
            return $this->back($c)->withErrors($errors)->withInput();
        }
        $key = $this->idempotencyKey($request);
        if ($key && CaseNoteRevision::where('case_id', $c->id)->where('idempotency_key', $key)->exists()) {
            return $this->back($c)->with('status', 'Esta informação já estava registrada.');
        }
        $viewer = $this->viewer($request);
        try {
            DB::transaction(function () use ($c, $data, $key, $viewer) {
                $n = CaseNoteRevision::create($data + [
                    'owner_id' => $c->owner_id, 'case_id' => $c->id, 'note_key' => Str::lower(Str::random(32)), 'revision' => 1,
                    'author_id' => $viewer->id, 'author_name' => mb_substr($viewer->name, 0, 120), 'idempotency_key' => $key,
                ]);
                // Histórico sem o texto clínico.
                $c->log('note_added', ['note_id' => $n->id, 'revision' => 1, 'category' => $n->category]);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->back($c)->with('status', 'Esta informação já estava registrada.');
        }

        return $this->back($c)->with('status', 'Informação clínica registrada.');
    }

    public function revise(Request $request, int $case, string $note)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        abort_unless(preg_match('/^[a-z0-9]{32}$/D', $note) === 1, 404);
        $current = CaseNoteRevision::where('case_id', $c->id)->where('note_key', $note)->orderByDesc('revision')->firstOrFail();
        [$data, $errors] = CaseNoteRevision::normalize($request->only(['category', 'noted_on', 'body']));
        if ($errors) {
            return $this->back($c)->withErrors($errors)->withInput();
        }
        $expected = (int) $request->input('expected_revision');
        if ($expected !== $current->revision) {
            return $this->back($c)->withErrors(['note' => 'Esta informação já foi corrigida (revisão '.$current->revision.'). Confira o texto atual antes de corrigir de novo.']);
        }
        if ($data['body'] === $current->body && $data['category'] === $current->category
            && $data['noted_on'] === $current->noted_on?->format('Y-m-d')) {
            return $this->back($c)->with('status', 'Nada mudou; nenhuma revisão criada.');
        }
        $viewer = $this->viewer($request);
        try {
            DB::transaction(function () use ($c, $current, $data, $viewer) {
                $n = CaseNoteRevision::create($data + [
                    'owner_id' => $c->owner_id, 'case_id' => $c->id, 'note_key' => $current->note_key,
                    'revision' => $current->revision + 1, 'previous_id' => $current->id,
                    'author_id' => $viewer->id, 'author_name' => mb_substr($viewer->name, 0, 120),
                ]);
                $c->log('note_revised', ['note_id' => $n->id, 'revision' => $n->revision, 'previous_id' => $current->id]);
            });
        } catch (UniqueConstraintViolationException) {
            // Duas correções simultâneas da mesma revisão: só a primeira vale.
            return $this->back($c)->withErrors(['note' => 'Esta informação acabou de ser corrigida em outra tela. Confira o texto atual.']);
        }

        return $this->back($c)->with('status', 'Correção registrada como nova revisão; a anterior foi preservada.');
    }

    private function idempotencyKey(Request $request): ?string
    {
        $k = (string) $request->input('idempotency_key', '');

        return preg_match('/^[a-z0-9]{32}$/D', $k) ? $k : null;
    }

    private function back(CaseFile $c)
    {
        return redirect()->to(route('gv.cases.timeline', $c).'#informacoes');
    }
}
