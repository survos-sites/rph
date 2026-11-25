<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ElementType;
use App\Repository\ScriptRepository;
use App\Service\ScenePlayerService;
use App\Voice\LineVoice;
use App\Voice\VoiceLibrary;
use App\Voice\VoiceResolver;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:voices', 'Generate dialogue speech for a script into the voice library on S3 (macOS say or VoiceStudio, per RPH_VOICE_ENGINE); no paid API calls')]
final class PrepareSceneVoicesCommand
{
    public function __construct(
        private readonly ScriptRepository $scripts,
        private readonly ScenePlayerService $player,
        private readonly VoiceResolver $voices,
        private readonly LineVoice $lines,
        private readonly VoiceLibrary $library,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Imported script ID')] string $scriptId,
        #[Option('Regenerate lines that are already cached')] bool $force = false,
    ): int {
        $script = $this->scripts->findWithElements($scriptId);
        if (!$script) {
            $io->error('Script not found.');

            return Command::FAILURE;
        }
        $profiles = $this->player->profiles($scriptId);
        $count = $created = 0;
        foreach ($script->scenes as $scene) {
            $previous = null;
            foreach ($scene->elements as $element) {
                [$previous, $before] = [$element, $previous];
                if (ElementType::Dialogue !== $element->type) {
                    continue;
                }
                $voice = $this->lines->forElement($profiles[$element->character?->name ?? ''] ?? [], $element, $before);
                if ($force || !$this->library->has($voice, $element->text)) {
                    if (null !== ($reason = $this->library->unavailableReason($voice->engine))) {
                        $io->error($reason.' The reader still works without speech.');

                        return Command::FAILURE;
                    }
                    if ($io->isVerbose()) {
                        $io->writeln(sprintf('<info>%s</info> %s <comment>%s</comment>', $element->character?->name, $element->text, $voice->instructions ?? ''));
                    }
                    if ($this->library->generate($voice, $element->text, $force)->generated) {
                        ++$created;
                    }
                }
                ++$count;
            }
        }
        $io->success(sprintf('%d dialogue blocks have voices in the library (%d newly generated).', $count, $created));

        return Command::SUCCESS;
    }
}
