<?php

/**
 * What mrmysql/youtube-transcript brings home from this machine alone, and with this package around it: the captions of
 * eight public videos. Run by hand on cloud servers (.github/workflows/measure.yml). Without a key the last row is left out.
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Suprsonic\YouTubeTranscript\TranscriptListFetcher;

require __DIR__ . '/../vendor/autoload.php';

const VIDEOS = ['jNQXAC9IVRw', 'dQw4w9WgXcQ', 'UF8uR6Z6KLc', 'arj7oStGLkU', '2QlAMaARtwA', 'D8iXZqJc1SU', 'j3XQVArxLJY', 'FPa4o9cjrUM'];

$factory = new HttpFactory();
$free = 'mrmysql/youtube-transcript ' . InstalledVersions::getPrettyVersion('mrmysql/youtube-transcript');
$fetchers = [$free => new MrMySQL\YoutubeTranscript\TranscriptListFetcher(new Client(['timeout' => 60]), $factory, $factory)];
if (getenv('SUPRSONIC_API_KEY')) {
    $fetchers['suprsonic/youtube-transcript ' . TranscriptListFetcher::VERSION] = new TranscriptListFetcher(new Client(['timeout' => 60]), $factory, $factory);
}
$summary = "| Library | Videos whose captions arrived |\n|---|---|\n";
foreach ($fetchers as $name => $fetcher) {
    $arrived = 0;
    foreach (VIDEOS as $id) {
        $start = microtime(true);
        try {
            $list = $fetcher->fetch($id);
            $transcript = $list->findTranscript($list->getAvailableLanguageCodes());
            $lines = $transcript->fetch();
            $arrived += $lines ? 1 : 0;
            $said = count($lines) . " lines of {$transcript->language_code}, languages: " . implode(' ', $list->getAvailableLanguageCodes());
        } catch (Throwable $why) {
            $said = (new ReflectionClass($why))->getShortName() . ' ' . mb_substr((string) preg_replace('/\s+/', ' ', $why->getMessage()), 0, 200);
        }
        printf("    %s: %s (%.1f s)\n", $id, $said, microtime(true) - $start);
    }
    $line = "| {$name} | {$arrived} of " . count(VIDEOS) . ' |';
    echo $line, "\n";
    $summary .= "{$line}\n";
}
if ($file = getenv('GITHUB_STEP_SUMMARY')) {
    file_put_contents($file, $summary, FILE_APPEND);
}
