<?php

namespace App\Providers;

use App\GoVision\Auth\Authenticator;
use App\GoVision\Auth\CoreAuthenticator;
use App\GoVision\Auth\LocalAuthenticator;
use App\GoVision\Evidence\EvidenceConnector;
use App\GoVision\Evidence\FixtureEvidenceConnector;
use App\GoVision\Evidence\V6EvidenceConnector;
use App\GoVision\Visual\FakeVisualProvider;
use App\GoVision\Visual\OpenAiVisualProvider;
use App\GoVision\Visual\VisualProvider;
use Illuminate\Support\ServiceProvider;

class GoVisionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Só navegação de página vira "página anterior" (ver StartSessionForPages).
        $this->app->singleton(\Illuminate\Session\Middleware\StartSession::class, fn ($app) => new \App\Http\Middleware\StartSessionForPages(
            $app->make(\Illuminate\Session\SessionManager::class),
            fn () => $app->make(\Illuminate\Contracts\Cache\Factory::class),
        ));
        $this->app->bind(\App\GoVision\Slicer\SlicerClient::class, fn () => \App\GoVision\Slicer\SlicerClient::fromConfig());
        $this->app->bind(\App\GoVision\Dicom\OrthancClient::class, fn () => \App\GoVision\Dicom\OrthancClient::fromConfig());
        $this->app->bind(Authenticator::class, fn () => match (config('govision.auth.driver')) {
            'core' => new CoreAuthenticator,
            default => new LocalAuthenticator,
        });
        $this->app->bind(VisualProvider::class, fn () => match (config('govision.visual.driver')) {
            'openai' => new OpenAiVisualProvider,
            default => new FakeVisualProvider,
        });
        $this->app->bind(EvidenceConnector::class, fn () => match (config('govision.evidence.driver')) {
            'v6' => new V6EvidenceConnector,
            default => new FixtureEvidenceConnector,
        });
        $this->app->bind(\App\GoVision\Phase\ConsolidationProvider::class, fn () => match (config('govision.phase.driver')) {
            'openai' => new \App\GoVision\Phase\OpenAiConsolidationProvider,
            default => new \App\GoVision\Phase\FakeConsolidationProvider,
        });
    }
}
