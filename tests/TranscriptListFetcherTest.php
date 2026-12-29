<?php

declare(strict_types=1);

namespace Suprsonic\YouTubeTranscript\Tests;

use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Container\Container;
use MrMySQL\YoutubeTranscript\Exception\AgeRestrictedException;
use MrMySQL\YoutubeTranscript\Exception\NoTranscriptFoundException;
use MrMySQL\YoutubeTranscript\Exception\TranscriptsDisabledException;
use MrMySQL\YoutubeTranscript\Exception\VideoUnavailableException;
use MrMySQL\YoutubeTranscript\Exception\YouTubeRequestFailedException;
use MrMySQL\YoutubeTranscript\TranscriptList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Suprsonic\YouTubeTranscript\Exception\SuprsonicException;
use Suprsonic\YouTubeTranscript\Laravel\YouTubeTranscriptServiceProvider;
use Suprsonic\YouTubeTranscript\TranscriptListFetcher;

final class TranscriptListFetcherTest extends TestCase
{
    private const VIDEO = 'jNQXAC9IVRw';
    private World $world;

    protected function setUp(): void
    {
        $this->world = new World();
        putenv('SUPRSONIC_API_KEY');
    }

    private function fetcher(?string $key = 'omk_test'): TranscriptListFetcher
    {
        $factory = new HttpFactory();

        return new TranscriptListFetcher($this->world, $factory, $factory, new NullLogger(), $key);
    }

    /** Whether the installed library tells a refused machine from a video without captions, as it does since 0.0.7. */
    private static function tells(): bool
    {
        return class_exists(AgeRestrictedException::class);
    }

    public function testWhatYouTubeGivesIsFree(): void
    {
        $list = $this->fetcher()->fetch(self::VIDEO);
        self::assertSame('from YouTube: en', $list->findTranscript(['en'])->fetch()[0]['text']);
        self::assertSame('from YouTube: de', $list->findTranscript(['de'])->fetch()[0]['text']);
        self::assertSame([], $this->world->paid);
    }

    /** @return iterable<string, array{string}> */
    public static function refusals(): iterable
    {
        foreach (World::REFUSALS as $refusal) {
            yield $refusal => [$refusal];
        }
    }

    #[DataProvider('refusals')]
    public function testWhatItRefusesComesInTheSameClasses(string $refusal): void
    {
        $this->world->refuses = $refusal;
        $list = $this->fetcher()->fetch(self::VIDEO);
        self::assertInstanceOf(TranscriptList::class, $list);
        self::assertSame('Me at the zoo', $list->getTitle());
        self::assertEqualsCanonicalizing(['en', 'de'], $list->getAvailableLanguageCodes());

        $spoken = $list->findTranscript(['en']);
        self::assertTrue($spoken->isGenerated());
        self::assertSame([['text' => 'All right & so here "we" are', 'start' => 1.2, 'duration' => 2.16]], $spoken->fetch());
        self::assertSame($spoken->fetch(), $spoken->fetch(), 'read twice, it is the same');
        self::assertCount(1, $this->world->paid, 'the list and the language spoken are one credit');

        self::assertSame('Also gut, hier sind wir', $list->findManuallyCreatedTranscript(['de'])->fetch()[0]['text']);
        $list->findTranscript(['de'])->fetch();
        self::assertCount(2, $this->world->paid);
        self::assertStringContainsString('English', $spoken->language . (class_exists(\Locale::class) ? '' : 'English'));

        $this->expectException(NoTranscriptFoundException::class);
        $list->findTranscript(['fr']);
    }

    public function testTheRequestIsWhatTheApiReads(): void
    {
        $this->world->refuses = 'bot';
        $this->fetcher()->fetch(self::VIDEO);
        [$request] = $this->world->paid;
        self::assertSame(['POST', 'https://suprsonic.ai/v1/video/info'], [$request->getMethod(), (string) $request->getUri()]);
        self::assertSame(['Bearer omk_test', 'youtube-transcript-php/' . TranscriptListFetcher::VERSION], [$request->getHeaderLine('Authorization'), $request->getHeaderLine('User-Agent')]);
        self::assertSame(['url' => 'https://www.youtube.com/watch?v=' . self::VIDEO, 'captions' => 'original', 'caption_times' => true], json_decode((string) $request->getBody(), true));
    }

    public function testATrackWithANameIsFoundByItsLanguage(): void
    {
        $this->world->refuses = 'bot';
        $written = ['automatic' => false, 'text' => 'Please visit us'];
        $this->world->captions = ['en-eEY6OEpapPo' => $written, 'es-419' => $written, 'pt-BR-a_c-efghijk' => $written, 'zh-Hans-CN' => $written];
        $list = $this->fetcher()->fetch(self::VIDEO);
        self::assertSame(['en', 'es-419', 'pt-BR', 'zh-Hans-CN'], $list->getAvailableLanguageCodes());
        self::assertSame('Please visit us', $list->findTranscript(['en'])->fetch()[0]['text']);
        self::assertCount(1, $this->world->paid);
        $list->findTranscript(['es-419'])->fetch();
        self::assertSame('es-419', json_decode((string) $this->world->paid[1]->getBody(), true)['captions']);
    }

    /** @return iterable<string, array{string}> */
    public static function filesRefused(): iterable
    {
        yield 'too many requests' => ['file 429'];
        yield 'nothing in it' => ['file empty'];
        yield 'no connection' => ['file unreachable'];
    }

    #[DataProvider('filesRefused')]
    public function testACaptionFileYouTubeKeepsBackIsReadToo(string $refusal): void
    {
        $list = $this->fetcher()->fetch(self::VIDEO);
        $this->world->refuses = $refusal;
        self::assertSame('Also gut, hier sind wir', $list->findTranscript(['de'])->fetch()[0]['text']);
        self::assertCount(1, $this->world->paid);
    }

    public function testATranslationStaysYouTubes(): void
    {
        self::assertSame('from YouTube: de to fr', $this->fetcher()->fetch(self::VIDEO)->findTranscript(['de'])->translate('fr')->fetch()[0]['text']);
        $list = $this->fetcher()->fetch(self::VIDEO);
        $this->world->refuses = 'file 429';
        try {
            $list->findTranscript(['de'])->translate('fr')->fetch();
            self::fail('YouTube refused it');
        } catch (YouTubeRequestFailedException) {
        }
        self::assertSame([], $this->world->paid);
    }

    public function testAVideoWithoutCaptionsIsOne(): void
    {
        $this->world->captions = [];
        try {
            $this->fetcher()->fetch(self::VIDEO);
            self::fail('it has none');
        } catch (TranscriptsDisabledException) {
        }
        self::assertCount(self::tells() ? 0 : 1, $this->world->paid);
        $this->world->refuses = '429';
        $this->expectException(TranscriptsDisabledException::class);
        $this->fetcher()->fetch(self::VIDEO);
    }

    public function testAVideoThatIsGoneIsNotAskedForTwice(): void
    {
        if (!self::tells()) {
            self::markTestSkipped('told apart since 0.0.7');
        }
        $this->world->status = 'This video is unavailable';
        try {
            $this->fetcher()->fetch(self::VIDEO);
            self::fail('it is gone');
        } catch (VideoUnavailableException) {
        }
        self::assertSame([], $this->world->paid);
    }

    public function testWithoutAKeyItSaysWhatYouTubeSaidAndWhereAKeyIs(): void
    {
        $this->world->refuses = '429';
        try {
            $this->fetcher(null)->fetch(self::VIDEO);
            self::fail('there is no key');
        } catch (YouTubeRequestFailedException $e) {
            self::assertInstanceOf(SuprsonicException::class, $e);
            self::assertSame('no_key', $e->errorCode);
            self::assertStringContainsString('SUPRSONIC_API_KEY', $e->getMessage());
            self::assertInstanceOf(YouTubeRequestFailedException::class, $e->getPrevious());
        }
        self::assertSame([], $this->world->paid);

        putenv('SUPRSONIC_API_KEY=omk_env');
        $this->fetcher(null)->fetch(self::VIDEO);
        self::assertSame('Bearer omk_env', $this->world->paid[0]->getHeaderLine('Authorization'));
    }

    public function testOutOfCreditsSaysWhereToBuyThem(): void
    {
        $this->world->refuses = 'bot';
        $this->world->errors = [['http' => 402, 'status' => 402, 'detail' => 'This needs 1 credit.', 'payment_url' => 'https://suprsonic.ai/plans?pack=9']];
        try {
            $this->fetcher()->fetch(self::VIDEO);
            self::fail('there are no credits');
        } catch (SuprsonicException $e) {
            self::assertSame([402, 'insufficient_credits', 'https://suprsonic.ai/plans?pack=9'], [$e->getCode(), $e->errorCode, $e->paymentUrl]);
            self::assertStringEndsWith('This needs 1 credit. https://suprsonic.ai/plans?pack=9', $e->getMessage());
        }
    }

    public function testABusyMomentIsWaitedOutOnce(): void
    {
        $this->world->refuses = 'bot';
        $busy = ['status' => 503, 'code' => 'busy', 'detail' => 'Busy just now.', 'is_retriable' => true, 'retry_after_seconds' => 0];
        $this->world->errors = [$busy];
        self::assertSame('Me at the zoo', $this->fetcher()->fetch(self::VIDEO)->getTitle());
        $this->world->errors = [$busy, $busy];
        $this->expectExceptionMessage('Busy just now.');
        $this->fetcher()->fetch(self::VIDEO);
    }

    public function testAWrongKeyIsSaidWhenACaptionFileIsReadToo(): void
    {
        $this->world->refuses = 'bot';
        $list = $this->fetcher()->fetch(self::VIDEO);
        $this->world->errors = [['http' => 401, 'title' => 'API key not found or revoked', 'status' => 401, 'detail' => null, 'get_key' => ['url' => 'https://suprsonic.ai/get-api-key']]];
        $this->expectException(YouTubeRequestFailedException::class);
        $this->expectExceptionMessage('API key not found or revoked https://suprsonic.ai/get-api-key');
        $list->findTranscript(['de'])->fetch();
    }

    public function testLaravelGivesOneWithTheKeyOfItsConfiguration(): void
    {
        $app = new Container();
        $app->instance('log', new NullLogger());
        $app->instance('config', new class () {
            public function get(string $name): string
            {
                return $name;
            }
        });
        (new YouTubeTranscriptServiceProvider($app))->register(); // @phpstan-ignore argument.type
        $fetcher = $app->make(TranscriptListFetcher::class);
        self::assertSame($fetcher, $app->make(TranscriptListFetcher::class));
        self::assertSame('services.suprsonic.key', (new \ReflectionProperty($fetcher, 'api_key'))->getValue($fetcher));
    }
}
