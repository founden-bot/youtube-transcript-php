# YouTube transcripts in PHP and Laravel, also on servers

The classes of [mrmysql/youtube-transcript](https://packagist.org/packages/mrmysql/youtube-transcript), for code that has to run on a
server.

What works on your own computer stops on a server, because YouTube refuses most of them:

```
RequestBlockedException: jNQXAC9IVRw: Sign in to confirm you're not a bot
TooManyRequestsException: jNQXAC9IVRw: YouTube responded with HTTP 429 Too Many Requests
TranscriptsDisabledException       (before version 0.0.7, for a video that does have captions)
```

Change one line, and the rest of your code stays as it is:

```diff
- use MrMySQL\YoutubeTranscript\TranscriptListFetcher;
+ use Suprsonic\YouTubeTranscript\TranscriptListFetcher;
```

```php
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Suprsonic\YouTubeTranscript\TranscriptListFetcher;

$factory = new HttpFactory();
$fetcher = new TranscriptListFetcher(new Client(), $factory, $factory);

$list = $fetcher->fetch('jNQXAC9IVRw');
foreach ($list->findTranscript(['en'])->fetch() as $line) {
    echo $line['start'], ' ', $line['text'], "\n";   // 1.2 All right, so here we are, in front of the elephants
}
```

YouTube is still asked first, by `mrmysql/youtube-transcript` itself, and what it gives is free. Only what it refuses is read through
[Suprsonic's API](https://suprsonic.ai/apis/video-info?utm_source=youtube-transcript-php&utm_medium=readme), and it comes back in the same
`TranscriptList` and `Transcript`. There is no proxy, cookie or browser to look after.

## Install

```bash
composer require suprsonic/youtube-transcript
```

Put a key in your environment, or in Laravel's `.env`:

```
SUPRSONIC_API_KEY=omk_...
```

A key comes with 25 free credits and needs no card:
[get a key](https://suprsonic.ai/get-api-key?utm_source=youtube-transcript-php&utm_medium=readme).

It needs PHP 8.2 or newer, and any PSR-18 HTTP client: Guzzle, as above, or Symfony's `Psr18Client`.

## What works on a server

The same eight videos with captions, read on eight of GitHub's own machines, 29 December 2026
([the runs](https://github.com/founden-bot/youtube-transcript-php/actions/workflows/measure.yml), and
[the script](https://github.com/founden-bot/youtube-transcript-php/blob/main/tests/measure.php) to run on your own server):

| | Transcripts read | On each machine |
|---|---|---|
| `mrmysql/youtube-transcript` 0.0.7 | 8 of 64 | 1 of 8 |
| `suprsonic/youtube-transcript` 0.1.0 | 64 of 64 | 8 of 8 |

The 56 it could not read were all refused with "Sign in to confirm you're not a bot".

## Laravel

The class is ready to be asked for, with the key from your `.env`:

```php
use Suprsonic\YouTubeTranscript\TranscriptListFetcher;

Route::get('/transcript/{id}', function (string $id, TranscriptListFetcher $youtube) {
    $list = $youtube->fetch($id);

    return $list->findTranscript($list->getAvailableLanguageCodes())->fetch();
});
```

The key can also stand in `config/services.php`, as `'suprsonic' => ['key' => env('SUPRSONIC_API_KEY')]`. Use that if you cache your
configuration.

## Symfony AI

Its YouTube tool makes `mrmysql/youtube-transcript` itself, so on a server it is refused too. This one does the same there:

```php
use Suprsonic\YouTubeTranscript\TranscriptListFetcher;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\HttpClient\Psr18Client;

#[AsTool('youtube_transcript', 'Fetches the transcript of a YouTube video')]
final class YoutubeTranscriber
{
    /** @param string $videoId The ID of the YouTube video */
    public function __invoke(string $videoId): string
    {
        $client = new Psr18Client();
        $list = (new TranscriptListFetcher($client, $client, $client))->fetch($videoId);

        return implode("\n", array_column($list->findTranscript($list->getAvailableLanguageCodes())->fetch(), 'text'));
    }
}
```

## What it costs

| | |
|---|---|
| A video whose captions YouTube gives your server | nothing |
| One it refuses: its languages, and the captions in the language spoken | 1 credit |
| Its captions in another language | 1 credit |
| A video without captions, or one that cannot be read | nothing |

500 credits are $9, once, valid for 12 months ([prices](https://suprsonic.ai/plans?utm_source=youtube-transcript-php&utm_medium=readme)). A list keeps what it
read, so reading the same transcript twice is one credit. For many videos a prepaid balance comes to $2 per 1,000.

## What is the same

- `fetch($video_id)`, and on the list `findTranscript()`, `findGeneratedTranscript()`, `findManuallyCreatedTranscript()`,
  `getAvailableLanguageCodes()` and `getTitle()`
- `Transcript::fetch()`, `isGenerated()`, `language` and `language_code`, and the SRT, WebVTT, JSON and text formatters of 0.0.7
- Its versions 0.0.5, 0.0.6 and 0.0.7

## What is different

- **Translations stay YouTube's.** `translate()` works where YouTube lets your server in. It answers most servers, and many homes, with
  429. The captions a video has in other languages are all in the list.
- A video YouTube refuses to your server is read in 5 to 30 seconds. Put it in a queue rather than in a web request where you can.

## When something goes wrong

What YouTube says about the video itself is passed on as it is: `TranscriptsDisabledException`, `NoTranscriptFoundException`,
`VideoUnavailableException`, `AgeRestrictedException`. When a refused video does not come through Suprsonic either, you get a
`SuprsonicException`. It is a `YouTubeRequestFailedException`, so the `catch` you have takes it too.

| `$e->errorCode` | |
|---|---|
| `no_key`, `wrong_key` | No key in `SUPRSONIC_API_KEY`, or one that is not known |
| `insufficient_credits` | Out of credits: `$e->paymentUrl` is where to buy more |
| `too_many_requests` | Too many at once: ask again in a minute |
| `unreachable` | The API could not be reached |

`$e->getPrevious()` is what YouTube said. Nothing is charged for an error.

## Good to know

- Only the address of a video YouTube refused is sent to Suprsonic, with your key.
- To save the video or its sound: [suprsonic/youtube-downloader](https://packagist.org/packages/suprsonic/youtube-downloader).
- Transcripts for [Python](https://github.com/founden-bot/youtube-transcript-api-suprsonic) and
  [Node](https://github.com/founden-bot/youtube-transcript-suprsonic) work the same way.
- Not affiliated with mrmysql/youtube-transcript or YouTube. Made by
  [Suprsonic](https://suprsonic.ai/?utm_source=youtube-transcript-php&utm_medium=readme); questions to support@suprsonic.ai or the
  [issues](https://github.com/founden-bot/youtube-transcript-php/issues).

MIT license.

## Direct S3 / R2 Delivery, 50 Clips for 3 Credits & Prepaid Packs

- **Direct S3 / Cloudflare R2 / GCS upload (`upload_url`):** Pass any presigned PUT URL to `POST https://suprsonic.ai/v1/video/download` so finished MP4, MP3, or M4A files land straight in your bucket with zero server disk or egress.
- **Frame-accurate clipping (`start_seconds` / `end_seconds`):** Cut up to **50 clips from one video within 24 hours for 3 credits total** (first clip charges 3 credits for MP4 or 2 for audio; clips 2 to 50 of the same video, quality, and format cost 0 extra credits).
- **Hosted Video MCP (Claude, Codex, Cursor, ChatGPT):** `https://suprsonic.ai/v1/mcp/video` ([Setup](https://suprsonic.ai/mcp?utm_source=github&utm_medium=readme&utm_campaign=php-transcript)).
- **Pricing (25 free credits on signup, failed calls cost 0 credits):**
  - [Starter Pack ($9 once, 500 credits, valid 12 months)](https://suprsonic.ai/get-api-key?buy_pack=starter_500&utm_source=github&utm_medium=readme&utm_campaign=php-transcript): ~166 MP4s or 250 audio files
  - [Builder Pack ($25 once, 2,000 credits, valid 12 months)](https://suprsonic.ai/get-api-key?buy_pack=builder_2000&utm_source=github&utm_medium=readme&utm_campaign=php-transcript): ~666 MP4s or 1,000 audio files
  - [Pro Plan ($29/mo, 2,000 credits/mo, 7-day free trial)](https://suprsonic.ai/plans?plan=pro&utm_source=github&utm_medium=readme&utm_campaign=php-transcript)
