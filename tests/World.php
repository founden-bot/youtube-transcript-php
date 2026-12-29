<?php

declare(strict_types=1);

namespace Suprsonic\YouTubeTranscript\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** YouTube, as it answers a machine it lets in or refuses, and Suprsonic's API beside it. Every request is written down. */
final class World implements ClientInterface
{
    public const REFUSALS = ['bot', 'captcha', '429', '403', 'unreachable', 'consent', 'token'];

    /** @var list<string> */
    public array $asked = [];
    /** @var list<RequestInterface> */
    public array $paid = [];
    /** How YouTube refuses the video's page, or its caption file ("file 429", "file empty"); null lets the machine in. */
    public ?string $refuses = null;
    /** @var array<string, array{automatic: bool, text: string}> what the video has, the language spoken first */
    public array $captions = [
        'en' => ['automatic' => true, 'text' => 'All right & so here "we" are'],
        'de' => ['automatic' => false, 'text' => 'Also gut, hier sind wir'],
    ];
    public ?string $status = null;
    /** @var list<array<string, mixed>> errors Suprsonic answers with, one for each ask, before it answers */
    public array $errors = [];

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();
        $this->asked[] = "{$uri->getHost()}{$uri->getPath()}";

        return $uri->getHost() === 'suprsonic.ai' ? $this->suprsonic($request) : $this->youtube($request);
    }

    private function youtube(RequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();
        if ($uri->getPath() === '/api/timedtext') {
            parse_str($uri->getQuery(), $file);

            return match ($this->refuses) {
                'file 429' => new Response(429),
                'file empty' => new Response(200),
                'file unreachable' => throw new ConnectException('Connection reset by peer', $request),
                default => new Response(200, [], '<?xml version="1.0"?><transcript><text start="1" dur="2">from YouTube: ' . $file['lang'] . (isset($file['tlang']) ? " to {$file['tlang']}" : '') . '</text></transcript>'),
            };
        }
        if ($uri->getPath() === '/watch') {
            return match ($this->refuses) {
                'captcha' => new Response(200, [], '<form class="g-recaptcha">'),
                '429' => new Response(429),
                '403' => new Response(403),
                'consent' => new Response(200, [], '<form action="https://consent.youtube.com/s"></form>'),
                'unreachable' => throw new ConnectException('Connection timed out', $request),
                default => new Response(200, [], '<meta name="title" content="Me at the zoo">{"INNERTUBE_API_KEY":"abc"}'),
            };
        }
        if ($this->refuses === 'bot') {
            return self::json(['playabilityStatus' => ['status' => 'LOGIN_REQUIRED', 'reason' => 'Sign in to confirm you’re not a bot']]);
        }
        if ($this->status) {
            return self::json(['playabilityStatus' => ['status' => 'ERROR', 'reason' => $this->status]]);
        }
        $tracks = [];
        foreach ($this->captions as $language => $one) {
            $tracks[] = ['baseUrl' => "https://www.youtube.com/api/timedtext?v=jNQXAC9IVRw&lang={$language}" . ($this->refuses === 'token' ? '&exp=xpe' : ''),
                'languageCode' => $language, 'isTranslatable' => true, 'name' => ['runs' => [['text' => $language]]]] + ($one['automatic'] ? ['kind' => 'asr'] : []);
        }

        return self::json(['playabilityStatus' => ['status' => 'OK']] + ($tracks ? ['captions' => ['playerCaptionsTracklistRenderer' => [
            'captionTracks' => $tracks, 'translationLanguages' => [['languageCode' => 'fr', 'languageName' => ['runs' => [['text' => 'French']]]]]]]] : []));
    }

    private function suprsonic(RequestInterface $request): ResponseInterface
    {
        $this->paid[] = $request;
        if ($error = array_shift($this->errors)) {
            return self::json(['success' => false, 'data' => null, 'error' => $error], $error['http'] ?? 200);
        }
        $asked = json_decode((string) $request->getBody(), true)['captions'];
        $language = $asked === 'original' ? array_key_first($this->captions) : $asked;
        $has = $this->captions[$language] ?? null;

        return self::json(['success' => true, 'data' => [
            'title' => 'Me at the zoo',
            'captions' => $has ? ['language' => $language, 'automatic' => $has['automatic'], 'transcript' => $has['text'], 'lines' => [['start' => 1.2, 'end' => 3.36, 'text' => $has['text']]]] : null,
            'captions_languages' => array_keys($this->captions),
        ], 'credits_used' => $this->captions ? 1 : 0]);
    }

    /** @param array<string, mixed> $said */
    private static function json(array $said, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($said));
    }
}
