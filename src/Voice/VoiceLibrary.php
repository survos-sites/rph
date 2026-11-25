<?php

declare(strict_types=1);

namespace App\Voice;

use League\Flysystem\FilesystemOperator;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Process\Process;

/**
 * The one way rph reaches generated dialogue audio: synthesis, storage, URLs, existence and timing.
 *
 * Clips live in voices.storage (Hetzner Object Storage, public objects) as {aa}/{key}.mp3, where key is
 * VoiceSpec::key(), with {key}.json beside each holding its seconds and speech range, so reusing a clip
 * needs no ffprobe. Derived audio (fx, retimed takes) is {aa}/{key}-{variant}.mp3. Nothing is written to
 * public/; players get absolute URLs under VOICES_PUBLIC_URL. Same shape as media-bundle's SpeechGenerator
 * (find / generate / url), which this can be swapped for once it ships as its own package.
 */
final class VoiceLibrary
{
    /** App URLs written before the audio moved to S3. resolve() and VoiceAudioController still accept them. */
    public const string LEGACY_PREFIX = '/media/voices/';
    private const string INDEX = 'rph.voices.index';
    private const string FILE = '/^(?<key>[0-9a-f]{64})(?:-(?<variant>[a-z0-9-]+))?\.mp3$/';

    /** @var array<string, SpeechSynthesizer> */
    private array $engines = [];
    /** @var array<string, ?string> */
    private array $unavailable = [];

    /** @param iterable<SpeechSynthesizer> $synthesizers */
    public function __construct(
        #[Autowire(service: 'voices.storage')] private readonly FilesystemOperator $storage,
        #[AutowireIterator('rph.speech_synthesizer')] iterable $synthesizers,
        private readonly AudioProbe $probe,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        #[Autowire('%env(VOICES_PUBLIC_URL)%')] private readonly string $publicUrl,
    ) {
        foreach ($synthesizers as $synthesizer) {
            $this->engines[$synthesizer->engine()] = $synthesizer;
        }
    }

    public function path(VoiceSpec $voice, string $text): string
    {
        return self::pathFor($voice->key($text));
    }

    /** The URL a line has, or will have once generated. */
    public function url(VoiceSpec $voice, string $text): string
    {
        return $this->publicUrl($this->path($voice, $text));
    }

    public function publicUrl(string $path): string
    {
        return rtrim($this->publicUrl, '/').'/'.$path;
    }

    /** Cheap check for pages that list many lines: a cached listing of the storage, not a request per line. */
    public function has(VoiceSpec $voice, string $text): bool
    {
        return isset($this->index()[$this->path($voice, $text)]);
    }

    /** The stored clip, or null; never synthesizes. */
    public function find(VoiceSpec $voice, string $text): ?VoiceClip
    {
        return $this->clipAt($this->path($voice, $text));
    }

    /** The stored clip for a VoiceSpec::key(), or null. */
    public function findKey(string $key): ?VoiceClip
    {
        return preg_match('/^[0-9a-f]{64}$/', $key) ? $this->clipAt(self::pathFor($key)) : null;
    }

    /** The stored clip at a URL in any form (see resolve()), or null. */
    public function findUrl(string $url): ?VoiceClip
    {
        $path = $this->resolve($url);

        return null === $path ? null : $this->clipAt($path);
    }

    /** The stored clip, synthesizing and storing it first when missing (or always, with $force). */
    public function generate(VoiceSpec $voice, string $text, bool $force = false): VoiceClip
    {
        $path = $this->path($voice, $text);
        if (!$force && null !== ($clip = $this->clipAt($path))) {
            return $clip;
        }

        return $this->store($path, $this->engine($voice->engine)->synthesize($text, $voice));
    }

    /**
     * A processed copy of a stored clip, kept beside it as {key}-{variant}.mp3 (fx, a retimed take).
     *
     * @param list<string> $ffmpegArguments arguments between input and output, e.g. ['-af', 'atempo=1.1']
     */
    public function derive(VoiceClip $source, string $variant, array $ffmpegArguments): VoiceClip
    {
        if (!preg_match('/^[a-z0-9-]+$/', $variant)) {
            throw new \InvalidArgumentException('Bad variant name '.$variant);
        }
        $path = substr($source->path, 0, -4).'-'.$variant.'.mp3';
        if (null !== ($clip = $this->clipAt($path))) {
            return $clip;
        }
        $in = $this->temporary('.mp3');
        $out = $this->temporary('.mp3');
        try {
            file_put_contents($in, $this->storage->read($source->path));
            (new Process(['ffmpeg', '-y', '-v', 'error', '-i', $in, ...$ffmpegArguments, $out]))->mustRun();

            return $this->store($path, (string) file_get_contents($out));
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }

    public function read(VoiceClip $clip): string
    {
        return $this->storage->read($clip->path);
    }

    /**
     * Storage path for a voice URL: a public URL under VOICES_PUBLIC_URL, or one of the app paths saved before
     * the move to S3, /media/voices/{key}[-variant].mp3 and /media/generated/{script}/fx/{key}-{fx}.mp3.
     */
    public function resolve(string $url): ?string
    {
        $base = rtrim($this->publicUrl, '/').'/';
        if (str_starts_with($url, $base)) {
            $path = substr($url, \strlen($base));

            return str_contains($path, '..') ? null : $path;
        }
        if (preg_match('#^/media/(?:voices|generated/[a-z0-9-]+/fx)/([^/]+)$#', $url, $match) && preg_match(self::FILE, $match[1], $file)) {
            return self::pathFor($file['key'], '' !== ($file['variant'] ?? '') ? $file['variant'] : null);
        }

        return null;
    }

    /** Null when the engine can synthesize here, otherwise why not. Checked once per engine. */
    public function unavailableReason(string $engine): ?string
    {
        if (!\array_key_exists($engine, $this->unavailable)) {
            $this->unavailable[$engine] = isset($this->engines[$engine]) ? $this->engines[$engine]->unavailableReason() : 'No synthesizer for '.$engine;
        }

        return $this->unavailable[$engine];
    }

    /** Stores audio made elsewhere (app:voices:upload), probing it and writing its sidecar. */
    public function store(string $path, string $audio): VoiceClip
    {
        if ('' === $audio) {
            throw new \RuntimeException('Generated audio is empty.');
        }
        $file = $this->temporary('.mp3');
        try {
            file_put_contents($file, $audio);
            $seconds = round($this->probe->duration($file), 3);
            if ($seconds <= 0) {
                throw new \RuntimeException('Generated audio is empty.');
            }
            [$start, $length] = $this->probe->speechRange($file, $seconds);
        } finally {
            @unlink($file);
        }
        $clip = new VoiceClip($path, $this->publicUrl($path), $seconds, $start, $length, true);
        $this->storage->write($path, $audio, ['ContentType' => 'audio/mpeg', 'mimetype' => 'audio/mpeg']);
        $this->storage->write(self::sidecarPath($path), json_encode($clip->sidecar(), \JSON_THROW_ON_ERROR), ['ContentType' => 'application/json', 'mimetype' => 'application/json']);
        $index = $this->cache->getItem(self::INDEX);
        if ($index->isHit()) {
            $this->cache->save($index->set([$path => true] + $index->get()));
        }

        return $clip;
    }

    public function exists(string $path): bool
    {
        return $this->storage->fileExists($path);
    }

    private function engine(string $engine): SpeechSynthesizer
    {
        if (null !== ($reason = $this->unavailableReason($engine))) {
            throw new \RuntimeException($reason);
        }

        return $this->engines[$engine];
    }

    private function clipAt(string $path): ?VoiceClip
    {
        $sidecar = self::sidecarPath($path);
        if ($this->storage->fileExists($sidecar)) {
            $meta = json_decode($this->storage->read($sidecar), true, flags: \JSON_THROW_ON_ERROR);

            return new VoiceClip($path, $this->publicUrl($path), (float) $meta['seconds'], (float) $meta['speechStart'], (float) $meta['speechDuration']);
        }
        if (!$this->storage->fileExists($path)) {
            return null;
        }
        // Audio without a sidecar (uploaded by hand): measure it once.
        $clip = $this->store($path, $this->storage->read($path));

        return new VoiceClip($clip->path, $clip->url, $clip->seconds, $clip->speechStart, $clip->speechDuration);
    }

    /** @return array<string, true> every stored clip path */
    private function index(): array
    {
        $item = $this->cache->getItem(self::INDEX);
        if (!$item->isHit()) {
            $paths = [];
            foreach ($this->storage->listContents('', true) as $entry) {
                if ($entry->isFile() && str_ends_with($entry->path(), '.mp3')) {
                    $paths[$entry->path()] = true;
                }
            }
            $this->cache->save($item->set($paths)->expiresAfter(600));
        }

        return $item->get();
    }

    private static function pathFor(string $key, ?string $variant = null): string
    {
        return substr($key, 0, 2).'/'.$key.(null === $variant ? '' : '-'.$variant).'.mp3';
    }

    private static function sidecarPath(string $path): string
    {
        return substr($path, 0, -4).'.json';
    }

    private function temporary(string $suffix): string
    {
        $base = tempnam(sys_get_temp_dir(), 'rph-voice-') ?: throw new \RuntimeException('Unable to create a temporary file.');
        rename($base, $base.$suffix);

        return $base.$suffix;
    }
}
