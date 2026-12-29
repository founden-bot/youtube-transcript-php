<?php

declare(strict_types=1);

namespace Suprsonic\YouTubeTranscript;

use MrMySQL\YoutubeTranscript\Exception\AgeRestrictedException;
use MrMySQL\YoutubeTranscript\Exception\InvalidVideoIdException;
use MrMySQL\YoutubeTranscript\Exception\PoTokenRequiredException;
use MrMySQL\YoutubeTranscript\Exception\TranscriptsDisabledException;
use MrMySQL\YoutubeTranscript\Exception\VideoUnavailableException;
use MrMySQL\YoutubeTranscript\Exception\YoutubeTranscriptExceptionInterface;
use MrMySQL\YoutubeTranscript\Transcript;
use MrMySQL\YoutubeTranscript\TranscriptList;
use MrMySQL\YoutubeTranscript\TranscriptListFetcher as FreeFetcher;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * mrmysql/youtube-transcript's fetcher, which goes on where YouTube refuses the machine it runs on.
 *
 * YouTube is asked first, for free. What it refuses ("Sign in to confirm you're not a bot", HTTP 429) is read through
 * Suprsonic (https://suprsonic.ai) and comes back in the same classes. A video without captions costs nothing.
 */
class TranscriptListFetcher extends FreeFetcher
{
    public const VERSION = '0.1.0';

    /** @param string|null $api_key your Suprsonic key. SUPRSONIC_API_KEY is read where none is given. */
    public function __construct(
        private ClientInterface $http_client,
        private RequestFactoryInterface $request_factory,
        private StreamFactoryInterface $stream_factory,
        private ?LoggerInterface $logger = null,
        #[\SensitiveParameter] private ?string $api_key = null,
    ) {
        parent::__construct($http_client, $request_factory, $stream_factory, $logger);
    }

    /** @return TranscriptList<string, Transcript> */
    public function fetch(string $video_id): TranscriptList
    {
        // A client for each list: it keeps the captions it read as long as the list is there, and no longer.
        $client = new CaptionsClient($this->http_client, $this->request_factory, $this->stream_factory, $this->api_key);
        try {
            $list = (new FreeFetcher($client, $this->request_factory, $this->stream_factory, $this->logger))->fetch($video_id);
            foreach ($list as $transcript) {
                if (str_contains($transcript->getUrl(), '&exp=xpe')) {
                    throw new PoTokenRequiredException("{$video_id}: YouTube wants a token for the captions");
                }
            }

            return $list;
        } catch (YoutubeTranscriptExceptionInterface|ClientExceptionInterface $refused) {
            if (self::isAboutTheVideo($refused)) {
                throw $refused;
            }
        }
        $this->logger?->info('YouTube refused {video_id} ({error}), asking Suprsonic', ['video_id' => $video_id, 'error' => $refused->getMessage()]);
        [$title, $tracks] = $client->tracks($video_id, $refused);

        return TranscriptList::build($client, $this->request_factory, $video_id, ['captionTracks' => $tracks], $title);
    }

    /** Whether another machine would be told the same. */
    private static function isAboutTheVideo(\Throwable $refused): bool
    {
        // Until 0.0.7 the library read a refusal as a video without captions. That version brought AgeRestrictedException.
        return $refused instanceof InvalidVideoIdException
            || $refused instanceof AgeRestrictedException
            || $refused instanceof VideoUnavailableException
            || ($refused instanceof TranscriptsDisabledException && class_exists(AgeRestrictedException::class));
    }
}
