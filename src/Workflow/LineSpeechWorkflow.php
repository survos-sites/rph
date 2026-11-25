<?php
namespace App\Workflow;

use App\Entity\LineSpeech;
use App\Timeline\AnimaticBuilder;
use App\Voice\VoiceLibrary;
use Survos\WorkflowExtrasBundle\Attribute\Place;
use Survos\WorkflowMessengerBundle\Attribute\Transition;
use Symfony\Component\Workflow\Attribute\{AsWorkflow, AsTransitionListener};
use Symfony\Component\Workflow\Event\TransitionEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsWorkflow(name: 'line_voice', supports: [LineSpeech::class])]
final readonly class LineSpeechWorkflow
{
    #[Place(initial: true, next: self::GENERATE)] public const PENDING = 'pending';
    #[Place] public const READY = 'ready';
    #[Transition(from: self::PENDING, to: self::READY, async: true, transport: 'line_voice.generate')]
    public const GENERATE = 'generate';

    public function __construct(
        private VoiceLibrary $library,
        private AnimaticBuilder $animatic,
        #[Autowire('%kernel.project_dir%')] private string $dir,
    ) {}

    #[AsTransitionListener('line_voice', self::GENERATE)]
    public function generate(TransitionEvent $event): void
    {
        /** @var LineSpeech $request */
        $request = $event->getSubject();
        $voice = $request->spec();
        $clip = $this->library->generate($voice, $request->text, $request->force);
        $request->duration = $clip->seconds;
        [$request->speechStart, $request->speechDuration] = [$clip->speechStart, $clip->speechDuration];
        $request->audioUrl = $clip->url;
        // The active request alone affects the edit; an older queued performance stays archived.
        $script = $request->element->scene->script;
        $source = $this->dir.'/data/animatics/'.$script->id.'.json';
        if ($request->element->speech === $request && is_file($source)) {
            $this->animatic->build($script, json_decode(file_get_contents($source), true, flags: JSON_THROW_ON_ERROR));
        }
    }
}
