<?php

declare(strict_types=1);

namespace App\Voice;

use Symfony\Component\Process\Process;

/** ffprobe/ffmpeg measurements of an audio file or URL. */
final class AudioProbe
{
    /** Seconds of audio, as ffprobe reports it. */
    public function duration(string $source): float
    {
        $process = new Process(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $source]);
        $process->mustRun();

        return (float) trim($process->getOutput());
    }

    /**
     * Where the speech starts and ends inside a generated line, so the edit can drop the engine's own padding.
     *
     * @return array{float, float} start and duration in seconds
     */
    public function speechRange(string $source, ?float $total = null): array
    {
        $total ??= $this->duration($source);
        $process = new Process(['ffmpeg', '-hide_banner', '-i', $source, '-af', 'silencedetect=n=-40dB:d=0.08', '-f', 'null', '-']);
        $process->mustRun();
        preg_match_all('/silence_start: ([\d.]+)/', $process->getErrorOutput(), $starts);
        preg_match_all('/silence_end: ([\d.]+)/', $process->getErrorOutput(), $ends);
        $start = isset($starts[1][0], $ends[1][0]) && (float) $starts[1][0] < 0.02 ? (float) $ends[1][0] : 0.0;
        $end = $total;
        // Trailing silence: older ffmpeg leaves the last silence open, newer ffmpeg closes it at end of stream.
        $lastStart = (float) (end($starts[1]) ?: $total);
        $lastEnd = (float) (end($ends[1]) ?: 0.0);
        if ($lastStart > $start && (count($starts[1]) > count($ends[1]) || $lastEnd >= $total - 0.05)) {
            $end = $lastStart;
        }
        // Keep a few frames of air on each side.
        $start = max(0.0, $start - 0.04);
        $end = min($total, $end + 0.08);

        return [round($start, 3), round(max(0.1, $end - $start), 3)];
    }
}
