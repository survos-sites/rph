<?php

declare(strict_types=1);

namespace App\Controller;

use App\Voice\VoiceLibrary;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Audio URLs saved before voices moved to S3 (in data/ catalogs, OTIO files and old LineSpeech rows) keep
 * working: they redirect to the clip in the VoiceLibrary. New URLs point at S3 directly.
 */
final class VoiceAudioController
{
    #[Route('/media/voices/{file}', name: 'voice_audio_legacy', requirements: ['file' => '[0-9a-f]{64}(-[a-z0-9-]+)?\.mp3'], methods: ['GET', 'HEAD'])]
    #[Route('/media/generated/{script}/fx/{file}', name: 'voice_fx_legacy', requirements: ['script' => '[a-z0-9-]+', 'file' => '[0-9a-f]{64}-[a-z0-9-]+\.mp3'], methods: ['GET', 'HEAD'])]
    public function __invoke(VoiceLibrary $library, string $file, string $script = ''): RedirectResponse
    {
        $legacy = '' === $script ? VoiceLibrary::LEGACY_PREFIX.$file : '/media/generated/'.$script.'/fx/'.$file;
        $path = $library->resolve($legacy) ?? throw new NotFoundHttpException();

        return (new RedirectResponse($library->publicUrl($path), 301))->setPublic()->setMaxAge(86400);
    }
}
