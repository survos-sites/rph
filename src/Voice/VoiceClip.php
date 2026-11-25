<?php

declare(strict_types=1);

namespace App\Voice;

/** A generated line (or a variant of one) as stored by VoiceLibrary. */
final readonly class VoiceClip
{
    public function __construct(
        /** Path inside voices.storage, e.g. "ab/ab12….mp3". */
        public string $path,
        /** Public URL the players and renderers use. */
        public string $url,
        public float $seconds,
        /** Where the speech starts inside the file and how long it lasts, without the engine's padding. */
        public float $speechStart,
        public float $speechDuration,
        /** True when this call synthesized or derived it, false when it was already stored. */
        public bool $generated = false,
    ) {}

    /** @return array{seconds: float, speechStart: float, speechDuration: float} */
    public function sidecar(): array
    {
        return ['seconds' => $this->seconds, 'speechStart' => $this->speechStart, 'speechDuration' => $this->speechDuration];
    }
}
