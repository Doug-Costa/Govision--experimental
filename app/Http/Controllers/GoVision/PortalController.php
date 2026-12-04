<?php

namespace App\Http\Controllers\GoVision;

use App\Http\Controllers\Controller;
use App\Models\GoVision\AnalysisRun;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Patient;
use Illuminate\Http\Request;

// Cópia da vitrine do DentalGO dentro do demonstrador: a mesma casca (topo e
// menu) com o GO Vision integrado. Conteúdo do portal vem do retrato em
// config/govision_portal.php; os dados do GO Vision são os do usuário logado.
class PortalController extends Controller
{
    public const TABS = ['principal' => 'Principal', 'videos' => 'Vídeos', 'revistas' => 'Revistas', 'livros' => 'Livros', 'canais' => 'Canais'];

    public function home(Request $request)
    {
        $owner = $request->attributes->get('viewer')->id;

        return view('govision.portal.home', [
            'tab' => 'principal',
            'stats' => [
                'patients' => Patient::ownedBy($owner)->count(),
                'cases' => CaseFile::ownedBy($owner)->count(),
                'analyses' => AnalysisRun::where('owner_id', $owner)->where('status', AnalysisRun::READY)->count(),
            ],
            'recent' => CaseFile::ownedBy($owner)->with('patient')->latest()->limit(3)->get(),
        ]);
    }

    public function section(string $tab)
    {
        abort_unless(isset(self::TABS[$tab]) && $tab !== 'principal', 404);

        return view('govision.portal.section', ['tab' => $tab]);
    }
}
