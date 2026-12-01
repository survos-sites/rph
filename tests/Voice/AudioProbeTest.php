<?php

declare(strict_types=1);

namespace App\Tests\Voice;

use App\Voice\AudioProbe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class AudioProbeTest extends TestCase
{
    public function testSpeechRangeDropsLeadingAndTrailingSilence(): void
    {
        $file = sys_get_temp_dir().'/rph-probe-'.bin2hex(random_bytes(4)).'.mp3';
        try {
            (new Process(['ffmpeg', '-v', 'error', '-y',
                '-f', 'lavfi', '-i', 'anullsrc=r=24000:cl=mono:d=0.5',
                '-f', 'lavfi', '-i', 'sine=frequency=440:duration=1',
                '-f', 'lavfi', '-i', 'anullsrc=r=24000:cl=mono:d=1',
                '-filter_complex', '[0][1][2]concat=n=3:v=0:a=1', '-ar', '24000', '-ac', '1', $file]))->mustRun();
            $probe = new AudioProbe();

            [$start, $length] = $probe->speechRange($file);

            self::assertEqualsWithDelta(2.5, $probe->duration($file), 0.1);
            self::assertEqualsWithDelta(0.46, $start, 0.06);
            self::assertEqualsWithDelta(1.12, $length, 0.08);
        } finally {
            @unlink($file);
        }
    }
}
