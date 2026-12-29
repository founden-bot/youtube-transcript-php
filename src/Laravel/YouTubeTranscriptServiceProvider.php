<?php

declare(strict_types=1);

namespace Suprsonic\YouTubeTranscript\Laravel;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Support\ServiceProvider;
use Suprsonic\YouTubeTranscript\TranscriptListFetcher;

/** Gives Laravel a TranscriptListFetcher with the key of config/services.php (`suprsonic.key`), or of SUPRSONIC_API_KEY. */
class YouTubeTranscriptServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TranscriptListFetcher::class, function ($app): TranscriptListFetcher {
            $factory = new HttpFactory();

            return new TranscriptListFetcher(new Client(['timeout' => 60]), $factory, $factory, $app['log'], $app['config']->get('services.suprsonic.key'));
        });
    }
}
