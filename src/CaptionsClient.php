<?php

declare(strict_types=1);

namespace Suprsonic\YouTubeTranscript;

use MrMySQL\YoutubeTranscript\Exception\NoTranscriptFoundException;
use MrMySQL\YoutubeTranscript\Exception\TranscriptsDisabledException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Suprsonic\YouTubeTranscript\Exception\SuprsonicException;

/**
 * @internal Your HTTP client, except for caption files: one that YouTube refuses is read through Suprsonic and answered in
 * the XML YouTube writes, so the library reads it as its own.
 */
final class CaptionsClient implements ClientInterface
{
    private const API = 'https://suprsonic.ai/v1/video/info';
    private const KEY_PAGE = 'https://suprsonic.ai/get-api-key?utm_source=youtube-transcript-php&utm_medium=package';
    /** A caption file's address at YouTube, with a mark on those YouTube is not asked for. */
    private const FILE = 'https://www.youtube.com/api/timedtext?v=%s&lang=%s&through=suprsonic';
    private const ORIGINAL = 'original';
    private const LONGEST_PAUSE = 10;

    /** @var array<string, string> the captions read so far, by language, as XML */
    private array $read = [];
    /** Suprsonic's last answer: what a caption file is answered with, its body aside. */
    private ?ResponseInterface $answer = null;

    public function __construct(
        private ClientInterface $theirs,
        private RequestFactoryInterface $request_factory,
        private StreamFactoryInterface $stream_factory,
        #[\SensitiveParameter] private ?string $key,
    ) {
        $this->key = $key ?: (getenv('SUPRSONIC_API_KEY') ?: ($_SERVER['SUPRSONIC_API_KEY'] ?? $_ENV['SUPRSONIC_API_KEY'] ?? null));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        parse_str($request->getUri()->getQuery(), $file);
        [$video_id, $language, $refused] = [$file['v'] ?? null, $file['lang'] ?? null, null];
        // `tlang` asks YouTube to translate a file. Suprsonic reads the captions a video has.
        if ($request->getUri()->getPath() !== '/api/timedtext' || isset($file['tlang']) || !is_string($video_id) || !is_string($language)) {
            return $this->theirs->sendRequest($request);
        }
        if (!isset($file['through'])) {
            try {
                $response = $this->theirs->sendRequest($request);
                $body = (string) $response->getBody();
                if ($response->getStatusCode() < 400 && $body !== '') {
                    return $response->withBody($this->stream_factory->createStream($body));
                }
                $refused = new \RuntimeException("{$video_id}: YouTube answered its captions with HTTP {$response->getStatusCode()} and " . strlen($body) . ' bytes');
            } catch (ClientExceptionInterface $refused) {
            }
        }
        if (!isset($this->read[$language]) && !$this->ask($video_id, $language, $refused)['captions']) {
            throw new NoTranscriptFoundException("{$video_id}: no captions in {$language}", 0, $refused);
        }
        assert($this->answer !== null);

        return $this->answer->withBody($this->stream_factory->createStream($this->read[$language]));
    }

    /**
     * A video's title and the captions it has, in the shape YouTube names them. Those in the language spoken are read
     * with it, the others when they are asked for.
     *
     * @return array{string, list<array<string, mixed>>}
     */
    public function tracks(string $video_id, \Throwable $refused): array
    {
        $video = $this->ask($video_id, self::ORIGINAL, $refused);
        $spoken = $video['captions']['language'] ?? null;
        $languages = array_unique([...($spoken === null ? [] : [$spoken]), ...($video['captions_languages'] ?? [])]);
        if (!$languages) {
            throw new TranscriptsDisabledException($video_id, 0, $refused);
        }
        $tracks = [];
        foreach ($languages as $language) {
            $automatic = $language === $spoken && $video['captions']['automatic'];
            $code = self::code($language);
            $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayName($code, 'en') : $code;
            $tracks[$code] ??= [
                'baseUrl' => sprintf(self::FILE, rawurlencode($video_id), rawurlencode($language)),
                'languageCode' => $code,
                'name' => ['runs' => [['text' => $automatic ? "{$name} (auto-generated)" : $name]]],
            ] + ($automatic ? ['kind' => 'asr'] : []);
        }

        return [(string) ($video['title'] ?? ''), array_values($tracks)];
    }

    /** The language of a track that also has a name: "en-eEY6OEpapPo" is one of the "en" captions, as YouTube itself says. */
    private static function code(string $language): string
    {
        return (string) preg_replace('/^([A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*?)-[\w-]{11}$/', '$1', $language);
    }

    /**
     * One credit, and none for a video without captions or one that cannot be read.
     *
     * @return array<string, mixed>
     */
    private function ask(string $video_id, string $language, ?\Throwable $refused): array
    {
        $youtube = $refused ? "YouTube refused this machine ({$refused->getMessage()}). " : '';
        if (!$this->key) {
            throw new SuprsonicException("{$youtube}With a key in SUPRSONIC_API_KEY its captions come through Suprsonic. 25 are free, no card: " . self::KEY_PAGE, 401, $refused, 'no_key');
        }
        $request = $this->request_factory->createRequest('POST', self::API)
            ->withHeader('Authorization', "Bearer {$this->key}")
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('User-Agent', 'youtube-transcript-php/' . TranscriptListFetcher::VERSION);
        $body = json_encode([
            'url' => "https://www.youtube.com/watch?v={$video_id}",
            'captions' => str_contains($language, '_') ? self::code($language) : $language,
            'caption_times' => true,
        ], JSON_THROW_ON_ERROR);
        for ($again = true; ; $again = false) {
            try {
                $response = $this->theirs->sendRequest($request->withBody($this->stream_factory->createStream($body)));
            } catch (ClientExceptionInterface $unreachable) {
                throw new SuprsonicException("{$youtube}Suprsonic could not be reached: {$unreachable->getMessage()}", 0, $refused ?? $unreachable, 'unreachable');
            }
            $said = json_decode((string) $response->getBody(), true);
            $said = is_array($said) ? $said : [];
            if ($said['success'] ?? false) {
                break;
            }
            $error = is_array($said['error'] ?? null) ? $said['error'] : [];
            $pause = (int) ($error['retry_after_seconds'] ?? 0);
            if (!$again || !($error['is_retriable'] ?? false) || $pause > self::LONGEST_PAUSE) {
                $this->refuse($error, $response->getStatusCode(), $youtube, $refused);
            }
            sleep($pause);
        }
        $video = $said['data'] ?? [];
        if ($captions = $video['captions'] ?? null) {
            $this->answer = $response->withoutHeader('Content-Length')->withStatus(200);
            $this->read[$captions['language']] = $xml = self::xml($captions['lines'] ?? []);
            if ($language !== self::ORIGINAL) {
                $this->read[$language] = $xml;
            }
        }

        return $video + ['captions' => null];
    }

    /** @param array<string, mixed> $error */
    private function refuse(array $error, int $status, string $youtube, ?\Throwable $refused): never
    {
        $status = (int) ($error['status'] ?? $status);
        $why = trim((string) ($error['detail'] ?? $error['title'] ?? "it answered HTTP {$status}"));
        $pay = $error['payment_url'] ?? null;
        $next = $pay ?? $error['get_key']['url'] ?? null;
        if ($next && !str_contains($why, $next)) {
            $why .= " {$next}";
        }
        $code = $error['code'] ?? [401 => 'wrong_key', 402 => 'insufficient_credits', 429 => 'too_many_requests'][$status] ?? null;
        throw new SuprsonicException("{$youtube}Suprsonic: {$why}", $status, $refused, $code, $pay);
    }

    /** @param list<array{start: float, end: float, text: string}> $lines */
    private static function xml(array $lines): string
    {
        $xml = '';
        foreach ($lines as $line) {
            $text = htmlspecialchars($line['text'], ENT_XML1 | ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED);
            $xml .= sprintf('<text start="%s" dur="%s">%s</text>', $line['start'], round($line['end'] - $line['start'], 3), $text);
        }

        return "<?xml version=\"1.0\" encoding=\"utf-8\" ?><transcript>{$xml}</transcript>";
    }
}
