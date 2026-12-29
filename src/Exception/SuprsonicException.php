<?php

declare(strict_types=1);

namespace Suprsonic\YouTubeTranscript\Exception;

use MrMySQL\YoutubeTranscript\Exception\YouTubeRequestFailedException;

/**
 * YouTube refused this machine, and the captions did not come through Suprsonic either: no key, no credits, or a video it
 * could not read. The message says which. A `catch` of YouTubeRequestFailedException takes it too, and getPrevious() is
 * what YouTube said.
 */
class SuprsonicException extends YouTubeRequestFailedException
{
    /**
     * @param string|null $errorCode  a word your code can read, such as "video_not_found" or "insufficient_credits"
     * @param string|null $paymentUrl where to buy credits, when they ran out
     */
    public function __construct(
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $paymentUrl = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
