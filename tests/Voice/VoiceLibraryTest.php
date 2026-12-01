<?php

declare(strict_types=1);

namespace App\Tests\Voice;

use App\Voice\AudioProbe;
use App\Voice\SpeechSynthesizer;
use App\Voice\VoiceLibrary;
use App\Voice\VoiceSpec;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Process\Process;

final class VoiceLibraryTest extends TestCase
{
    private const string BASE = 'https://fsn1.your-objectstorage.com/museado/rph/voices';

    private Filesystem $storage;
    private int $calls = 0;
    private ?string $unavailable = null;

    protected function setUp(): void
    {
        $this->storage = new Filesystem(new InMemoryFilesystemAdapter());
    }

    public function testGeneratesOnceAndStoresAudioWithSidecar(): void
    {
        $library = $this->library();
        $voice = new VoiceSpec('voicestudio', 'expr-voice-2-m', 'kittentts');
        $key = $voice->key('Hello');
        $path = substr($key, 0, 2).'/'.$key.'.mp3';

        self::assertNull($library->find($voice, 'Hello'));
        self::assertFalse($library->has($voice, 'Hello'));
        $clip = $library->generate($voice, 'Hello');

        self::assertTrue($clip->generated);
        self::assertSame($path, $clip->path);
        self::assertSame(self::BASE.'/'.$path, $clip->url);
        self::assertSame($clip->url, $library->url($voice, 'Hello'));
        self::assertEqualsWithDelta(1.0, $clip->seconds, 0.1);
        self::assertTrue($this->storage->fileExists($path));
        self::assertSame(['seconds', 'speechStart', 'speechDuration'], array_keys(json_decode($this->storage->read(substr($path, 0, -4).'.json'), true)));
        self::assertTrue($library->has($voice, 'Hello'));

        $again = $library->generate($voice, 'Hello');
        self::assertFalse($again->generated);
        self::assertSame(1, $this->calls);
        self::assertEquals($clip->sidecar(), $again->sidecar());

        $library->generate($voice, 'Hello', force: true);
        self::assertSame(2, $this->calls);
    }

    public function testResolvesLegacyAndPublicUrls(): void
    {
        $library = $this->library();
        $key = str_repeat('ab', 32);

        self::assertSame('ab/'.$key.'.mp3', $library->resolve('/media/voices/'.$key.'.mp3'));
        self::assertSame('ab/'.$key.'-slot42.mp3', $library->resolve('/media/voices/'.$key.'-slot42.mp3'));
        self::assertSame('ab/'.$key.'-phone.mp3', $library->resolve('/media/generated/xmas/fx/'.$key.'-phone.mp3'));
        self::assertSame('ab/'.$key.'.mp3', $library->resolve(self::BASE.'/ab/'.$key.'.mp3'));
        self::assertNull($library->resolve('/media/cast/oz/lion.svg'));
        self::assertNull($library->resolve(self::BASE.'/../secret'));
    }

    public function testDerivesAVariantBesideTheClip(): void
    {
        $library = $this->library();
        $clip = $library->generate(new VoiceSpec('voicestudio', 'v', 'kittentts'), 'Hi');

        $slow = $library->derive($clip, 'slot30', ['-af', 'atempo=0.5']);

        self::assertSame(substr($clip->path, 0, -4).'-slot30.mp3', $slow->path);
        self::assertEqualsWithDelta(2.0, $slow->seconds, 0.15);
        self::assertSame($slow->url, $library->findUrl('/media/voices/'.basename($slow->path))?->url);
    }

    public function testUnavailableEngineSynthesizesNothing(): void
    {
        $this->unavailable = 'VoiceStudio is not reachable.';

        $this->expectExceptionMessage('VoiceStudio is not reachable.');
        $this->library()->generate(new VoiceSpec('voicestudio', 'v', 'kittentts'), 'Hi');
    }

    private function library(): VoiceLibrary
    {
        $engine = new class($this) implements SpeechSynthesizer {
            public function __construct(private VoiceLibraryTest $test) {}

            public function engine(): string
            {
                return VoiceSpec::VOICESTUDIO;
            }

            public function unavailableReason(): ?string
            {
                return $this->test->unavailable();
            }

            public function synthesize(string $text, VoiceSpec $voice): string
            {
                return $this->test->speak();
            }
        };

        return new VoiceLibrary($this->storage, [$engine], new AudioProbe(), new ArrayAdapter(), self::BASE.'/');
    }

    /** @internal for the fake engine */
    public function unavailable(): ?string
    {
        return $this->unavailable;
    }

    /** @internal one second of tone, as an engine would return it */
    public function speak(): string
    {
        ++$this->calls;
        $process = new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=1', '-ar', '24000', '-ac', '1', '-f', 'mp3', '-']);
        $process->mustRun();

        return $process->getOutput();
    }
}
