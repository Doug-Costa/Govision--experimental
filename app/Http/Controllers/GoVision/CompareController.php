<?php

namespace App\Http\Controllers\GoVision;

use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\AnalysisRun;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Exam;
use Illuminate\Http\Request;

// Caso longitudinal, etapa 2: dois exames do mesmo caso lado a lado. Somente visualização:
// sem sobreposição, registro automático, medição ou declaração de progressão.
class CompareController extends Controller
{
    use OwnsRecords;

    public function show(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $mode = $request->query('modo') === 'contexto' ? 'contexto' : 'temporal';

        // Seleção pela galeria (sel[]): ordena pela data de aquisição quando ela decide; senão mantém a ordem escolhida.
        $sel = $request->query('sel');
        if (is_array($sel)) {
            $ids = array_values(array_unique(array_map('intval', array_filter($sel, 'is_scalar'))));
            if (count($ids) !== 2) {
                return redirect()->route('gv.cases.timeline', $c)->withErrors(['compare' => 'Selecione exatamente dois arquivos para comparar.']);
            }
            [$a, $b] = [$this->exam($c, $ids[0]), $this->exam($c, $ids[1])];
            if ($a->acquired_on && $b->acquired_on && $a->acquired_on->gt($b->acquired_on)) {
                [$a, $b] = [$b, $a];
            }

            return redirect()->route('gv.cases.compare', [$c, 'a' => $a->id, 'b' => $b->id] + ($mode === 'contexto' ? ['modo' => 'contexto'] : []));
        }

        $a = $this->exam($c, (int) $request->query('a'));
        $b = $this->exam($c, (int) $request->query('b'));
        abort_if($a->id === $b->id, 404);

        return view('govision.cases.compare', [
            'case' => $c->load('patient'), 'a' => $a, 'b' => $b, 'mode' => $mode,
            'warnings' => self::warnings($a, $b, $mode),
            'linkable' => $a->modality === $b->modality,
            'annotated' => [$a->id => $this->annotatedRun($a), $b->id => $this->annotatedRun($b)],
        ]);
    }

    private function exam(CaseFile $c, int $id): Exam
    {
        return Exam::where('owner_id', $c->owner_id)->where('case_id', $c->id)->findOrFail($id);
    }

    // Imagem anotada (marcações aprovadas) só quando a análise do exame está pronta.
    private function annotatedRun(Exam $e): ?AnalysisRun
    {
        $run = $e->latestRun();

        return $run && $run->status === AnalysisRun::READY ? $run : null;
    }

    /** Avisos exibidos na tela: dados indeterminados continuam indeterminados. */
    public static function warnings(Exam $a, Exam $b, string $mode): array
    {
        $w = [];
        if ($a->modality !== $b->modality) {
            $w[] = $mode === 'contexto'
                ? 'Leitura complementar entre modalidades diferentes: indique de qual imagem vem cada observação; discordâncias ficam para revisão profissional.'
                : 'Modalidades diferentes ('.$a->modalityLabel().' e '.$b->modalityLabel().'): use como contexto complementar, não como comparação temporal.';
        }
        if ($mode === 'temporal') {
            foreach ([$a, $b] as $e) {
                if (! $e->acquired_on) {
                    $w[] = 'Data de aquisição não informada no #'.$e->id.': confirme qual exame é o anterior e qual é o atual.';
                }
            }
            if ($a->acquired_on && $b->acquired_on) {
                if ($a->acquired_on->equalTo($b->acquired_on)) {
                    $w[] = 'Os dois exames têm a mesma data de aquisição: confirme os papéis de anterior e atual.';
                } elseif ($a->acquired_on->gt($b->acquired_on)) {
                    $w[] = 'Pelas datas, o exame marcado como anterior (#'.$a->id.') é o mais recente. Use "Trocar anterior e atual" se for o caso.';
                }
            }
        }
        if (! $a->region || ! $b->region) {
            if (in_array('periapical', [$a->modality, $b->modality], true) || str_contains($a->modality.$b->modality, 'photo')) {
                $w[] = 'Região não informada em ao menos um dos arquivos: a correspondência entre as imagens não foi confirmada.';
            }
        } elseif ($a->region !== $b->region) {
            $w[] = 'Regiões informadas diferentes ('.$a->regionLabel().' e '.$b->regionLabel().'): confira se mostram a mesma área.';
        }
        if ($a->laterality && $b->laterality && $a->laterality !== $b->laterality) {
            $w[] = 'Lados informados diferentes: confira a orientação das imagens.';
        } elseif (! $a->laterality || ! $b->laterality) {
            if ($a->modality !== 'panoramic' || $b->modality !== 'panoramic') {
                $w[] = 'Lado indeterminado em ao menos um dos arquivos.';
            }
        }

        return $w;
    }
}
