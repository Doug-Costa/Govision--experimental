<?php

namespace App\Http\Controllers\GoVision;

use App\GoVision\Support\FictitiousData;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Patient;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PatientController extends Controller
{
    use OwnsRecords;

    public function index(Request $request)
    {
        $owner = $this->viewer($request)->id;
        $q = Str::lower(Str::ascii(trim((string) $request->query('q'))));
        // Nomes criptografados: filtro em memória, restrito aos registros do próprio dono.
        $patients = Patient::ownedBy($owner)->withCount('cases')->latest()->limit(500)->get();
        $cases = CaseFile::ownedBy($owner)->with('patient')->latest()->limit(200)->get();
        if ($q !== '') {
            $match = fn (string $s) => str_contains(Str::lower(Str::ascii($s)), $q);
            $patients = $patients->filter(fn ($p) => $match($p->name))->values();
            $cases = $cases->filter(fn ($c) => $match($c->title) || $match($c->patient->name))->values();
        }

        return view('govision.patients.index', ['patients' => $patients, 'cases' => $cases->take(30), 'q' => $request->query('q')]);
    }

    public function create()
    {
        return view('govision.patients.create');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'extra_contact' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:120', function ($attr, $v, $fail) {
                if ($v && ! FictitiousData::isFictitiousEmail($v)) {
                    $fail('Use um e-mail fictício (ex.: nome@exemplo.com.br).');
                }
            }],
            'cpf' => ['nullable', 'string', 'max:20', function ($attr, $v, $fail) {
                if ($v === null || $v === '') {
                    return;
                }
                if (strlen(FictitiousData::digits($v)) !== 11) {
                    $fail('Informe 11 dígitos.');
                } elseif (FictitiousData::isValidCpf($v)) {
                    $fail('Este CPF parece real. O demonstrador aceita somente CPFs fictícios.');
                }
            }],
            'return_to_case' => ['nullable', 'boolean'],
        ]);
        $cpf = FictitiousData::digits($data['cpf'] ?? '');
        $patient = Patient::create([
            'owner_id' => $this->viewer($request)->id,
            'name' => trim($data['name']),
            'phone' => $data['phone'] ?? null,
            'extra_contact' => $data['extra_contact'] ?? null,
            'email' => $data['email'] ?? null,
            'cpf' => $cpf ?: null,
            'cpf_last4' => $cpf ? substr($cpf, -4) : null,
        ]);
        if ($request->expectsJson()) {
            return response()->json(['id' => $patient->id], 201);
        }

        return $request->boolean('return_to_case')
            ? redirect()->route('gv.cases.create', ['patient' => $patient->id])
            : redirect()->route('gv.patients.show', $patient);
    }

    public function show(Request $request, int $patient)
    {
        $p = $this->owned($request, Patient::class, $patient);
        $p->load(['cases.exams' => fn ($q) => $q->with('runs')]);

        return view('govision.patients.show', ['patient' => $p]);
    }
}
