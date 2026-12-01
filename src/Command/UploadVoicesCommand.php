<?php

declare(strict_types=1);

namespace App\Command;

use App\Voice\VoiceLibrary;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * One-time move of the old local voice cache into the VoiceLibrary: public/media/voices/*.mp3 and the fx
 * copies under public/media/generated/<script>/fx/. Each file keeps its key, so the legacy URLs saved in
 * data/ resolve to it, and nothing has to be synthesized again.
 */
#[AsCommand('app:voices:upload', 'Upload the local voice cache (public/media/voices and fx copies) to the voice library on S3')]
final class UploadVoicesCommand
{
    public function __construct(
        private readonly VoiceLibrary $library,
        private readonly Connection $db,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('public/ directory holding the old cache, if not this project\'s')] ?string $from = null,
        #[Option('Also point LineSpeech rows that still hold /media/voices/ paths at the S3 URLs')] bool $rewriteDb = false,
    ): int {
        $public = rtrim($from ?? $this->projectDir.'/public', '/');
        $files = [...(glob($public.'/media/voices/*.mp3') ?: []), ...(glob($public.'/media/generated/*/fx/*.mp3') ?: [])];
        if ([] === $files) {
            $io->warning('No local voice cache under '.$public);

            return Command::SUCCESS;
        }
        $uploaded = $present = $skipped = 0;
        foreach ($files as $file) {
            $legacy = substr($file, \strlen($public));
            $path = $this->library->resolve($legacy);
            if (null === $path) {
                ++$skipped;
                $io->writeln('Skipped (not a voice key): '.$legacy, SymfonyStyle::VERBOSITY_VERBOSE);
                continue;
            }
            if ($this->library->exists($path)) {
                ++$present;
                continue;
            }
            $this->library->store($path, (string) file_get_contents($file));
            ++$uploaded;
            $io->writeln($legacy.' → '.$path, SymfonyStyle::VERBOSITY_VERBOSE);
        }
        $io->success(sprintf('%d uploaded, %d already in the library, %d skipped.', $uploaded, $present, $skipped));
        if ($rewriteDb) {
            $rewritten = 0;
            foreach ($this->db->fetchAllAssociative("SELECT id, audio_url FROM rph_line_speech WHERE audio_url LIKE '/media/%'") as $row) {
                if (null !== ($path = $this->library->resolve($row['audio_url']))) {
                    $rewritten += $this->db->update('rph_line_speech', ['audio_url' => $this->library->publicUrl($path)], ['id' => $row['id']]);
                }
            }
            $io->success(sprintf('%d LineSpeech rows now point at S3.', $rewritten));
        }

        return Command::SUCCESS;
    }
}
