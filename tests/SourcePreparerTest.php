<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use SrtFixer\SourcePreparer;
use SrtFixer\SrtTranslationFixer;
use SrtValidator\ReadabilityChecker;
use SrtValidator\SubtitleLoader;

/**
 * Unit tests for the --prepare source splitter: the projection rule,
 * dialogue/clause splitting, timing tiling, the fix-point property, the
 * factor override and the residual handoff. The ja profile (4 cps /
 * 13 cpl / 2 lines = 26 display chars at factor 0.75) drives the
 * numbers.
 */
final class SourcePreparerTest extends TestCase
{
    private $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/srt-preparer-test-' . uniqid();
        mkdir($this->tmp, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->tmp);
    }

    public function testOverCapacityCueIsSplitIntoFittingParts(): void
    {
        $file = $this->writeSrt('long.srt', [
            [0.0, 4.0, 'The quick brown fox jumps over the lazy dog near the riverbank today'],
            [10.0, 12.0, 'ok'],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'ja');

        $this->assertTrue($result['applied']);
        $this->assertSame(1, $result['summary']['cues_split']);
        $this->assertSame(3, $result['summary']['cues_after']);
        $this->assertCount(1, $result['splits']);
        $this->assertSame(2, $result['splits'][0]['parts']);

        // Text preserved (modulo whitespace: a split consumes its break
        // space), in order - compared as whitespace-normalized strings.
        $normalize = fn (string $s): string => trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        $original = implode(' ', $this->loadBlocks($file)[0]['lines']);
        $parts = array_slice($result['blocks'], 0, (int) $result['splits'][0]['parts']);
        $prepared = implode(' ', array_map(
            fn (array $block): string => implode(' ', $block['lines']),
            $parts
        ));
        $this->assertSame($normalize($original), $normalize($prepared));

        // Every part fits the display capacity under the projection.
        foreach ($parts as $block) {
            $chars = ReadabilityChecker::plainLength((string) $block['lines'][0]);
            $this->assertLessThanOrEqual(26, (int) ceil($chars * $result['factor']), 'part projects over capacity');
            $this->assertGreaterThanOrEqual(SourcePreparer::MIN_PART_CHARS, $chars);
        }
    }

    public function testSplitTimingTilesTheOriginalInterval(): void
    {
        $file = $this->writeSrt('tiles.srt', [
            [2.0, 6.0, 'The quick brown fox jumps over the lazy dog near the riverbank today'],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'ja');
        $blocks = $result['blocks'];

        $this->assertSame(2.0, $blocks[0]['start'], 'first part inherits the cue start');
        $this->assertSame(6.0, end($blocks)['end'], 'last part inherits the cue end');
        for ($i = 1; $i < count($blocks); $i++) {
            $this->assertSame($blocks[$i - 1]['end'], $blocks[$i]['start'], "part $i must start where its predecessor ends");
            $this->assertGreaterThan($blocks[$i]['start'], $blocks[$i]['end'], "part $i must be non-degenerate");
        }
    }

    public function testLongCueGetsTheMinimumPartDuration(): void
    {
        $file = $this->writeSrt('floor.srt', [
            [0.0, 4.0, 'The quick brown fox jumps over the lazy dog near the riverbank today'],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'ja');
        foreach ($result['blocks'] as $block) {
            $this->assertGreaterThanOrEqual(
                SourcePreparer::MIN_PART_DURATION,
                $block['end'] - $block['start'],
                'a 4s cue can afford the floor for every part'
            );
        }
    }

    public function testShortCueSplitsProportionallyWithoutTheFloor(): void
    {
        // 0.8s < 2 x MIN_PART_DURATION: no floor is clampable, the split
        // is purely proportional and still tiles exactly.
        $file = $this->writeSrt('tiny.srt', [
            [0.0, 0.8, 'The quick brown fox jumps over the lazy dog near the riverbank today'],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'ja');
        $blocks = $result['blocks'];
        $this->assertSame(0.0, $blocks[0]['start']);
        $this->assertSame(0.8, end($blocks)['end']);
        $this->assertSame($blocks[0]['end'], $blocks[1]['start']);
        foreach ($blocks as $block) {
            $this->assertGreaterThan(0.0, $block['end'] - $block['start']);
        }
    }

    public function testDialogueCueSplitsPerSpeakerLine(): void
    {
        $file = $this->writeSrt('dialogue.srt', [
            [10.0, 14.0, "- Where did you find it\n- In the attic chest"],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'ja');

        $this->assertTrue($result['applied']);
        $this->assertSame(2, $result['summary']['cues_after']);
        $this->assertSame('- Where did you find it', $result['blocks'][0]['lines'][0]);
        $this->assertSame('- In the attic chest', $result['blocks'][1]['lines'][0]);
        $this->assertSame(10.0, $result['blocks'][0]['start']);
        $this->assertSame(14.0, end($result['blocks'])['end']);
    }

    public function testUnderCapacityDialogueCuePassesThroughUntouched(): void
    {
        // The whole cue projects under the budget: need-driven means the
        // dialogue heuristic does not split it either.
        $file = $this->writeSrt('small-dialogue.srt', [
            [10.0, 14.0, "- Up yours!\n- Get out of the way!"],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'ja');

        $this->assertSame([], $result['splits']);
        $this->assertSame(1, $result['summary']['cues_after']);
        $this->assertSame('- Up yours!', $result['blocks'][0]['lines'][0]);
        $this->assertSame('- Get out of the way!', $result['blocks'][0]['lines'][1]);
    }

    public function testDialogueLineIsNotMergedBackWhenItFits(): void
    {
        // A lone leading dash is punctuation, not dialogue, and the cue
        // is under capacity anyway: one speaker, one cue, untouched.
        $file = $this->writeSrt('dash.srt', [
            [10.0, 14.0, '- Only one speaker'],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'ja');
        $this->assertSame(1, $result['summary']['cues_after']);
        $this->assertSame([], $result['splits']);
    }

    public function testUnderCapacityCuePassesThroughUntouched(): void
    {
        $file = $this->writeSrt('short.srt', [
            [0.0, 2.0, 'ok'],
            [3.0, 5.0, 'also fine'],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'ja');

        $this->assertSame([], $result['splits']);
        $this->assertSame(2, $result['summary']['cues_after']);
        $this->assertSame('ok', $result['blocks'][0]['lines'][0]);
        $this->assertSame(3.0, $result['blocks'][1]['start']);
        $this->assertSame(5.0, $result['blocks'][1]['end']);
    }

    public function testUnbreakableTokenIsReportedAsResidual(): void
    {
        $token = str_repeat('x', 40); // no whitespace, no punctuation
        $file = $this->writeSrt('token.srt', [
            [0.0, 4.0, $token],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'ja');

        $this->assertTrue($result['applied'], 'an unsplittable cue is residual, not a gate failure');
        $this->assertSame(1, $result['summary']['cues_after']);
        $this->assertCount(1, $result['residual']);
        $this->assertSame('projected_over_capacity', $result['residual'][0]['type']);
        $this->assertSame(30, $result['residual'][0]['projected'], '40 chars x 0.75 = 30');
        $this->assertSame(26, $result['residual'][0]['char_budget']);
        $this->assertSame($token, $result['residual'][0]['text']);
    }

    public function testUnevenSplitRetriesWithMoreParts(): void
    {
        // 69 plain chars, projected 52: a 2-part even split leaves one
        // part over the 26-char budget (39 chars), so the preparer must
        // step up to 3 parts instead of giving up.
        $file = $this->writeSrt('retry.srt', [
            [204.677, 208.675, "\"Who's the black private dick\nthat's a sex machine to all the chicks?"],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'ja');

        $this->assertTrue($result['applied']);
        $this->assertSame([], $result['residual'], 'a fitting 3-part split exists - no residual');
        $this->assertSame(3, $result['summary']['cues_after']);
        foreach ($result['blocks'] as $block) {
            $chars = ReadabilityChecker::plainLength((string) $block['lines'][0]);
            $this->assertLessThanOrEqual(26, (int) ceil($chars * $result['factor']));
        }
    }

    public function testSecondRunOverItsOwnOutputIsAFixPoint(): void
    {
        $file = $this->writeSrt('twice.srt', [
            [0.0, 4.0, 'The quick brown fox jumps over the lazy dog near the riverbank today'],
            [10.0, 14.0, "- Where did you find it\n- In the attic chest"],
        ]);

        $first = (new SourcePreparer())->prepare($file, 'ja');
        $this->assertTrue($first['applied']);
        $out = $this->tmp . '/once.srt';
        (new SrtTranslationFixer())->toFile($first, $out);

        $second = (new SourcePreparer())->prepare($out, 'ja');
        $this->assertSame([], $second['splits'], 're-preparing the output finds nothing to split');
        $this->assertSame(0, $second['summary']['projected_over_after']);
        $this->assertSame(count($first['blocks']), $second['summary']['cues_after']);
    }

    public function testFactorOverrideChangesSplitting(): void
    {
        // 28 plain chars: x0.75 = 21 (fits), x1.0 = 28 (over 26).
        $text = 'One two three four five six seven';
        $file = $this->writeSrt('factor.srt', [
            [0.0, 4.0, $text],
        ]);

        $default = (new SourcePreparer())->prepare($file, 'ja');
        $this->assertSame([], $default['splits'], 'default factor leaves the cue alone');
        $this->assertSame(0.75, $default['factor'], 'the ja profile is CJK-class -> 0.75');

        $preparer = new SourcePreparer();
        $preparer->setFactorOverride(1.0);
        $strict = $preparer->prepare($file, 'ja');
        $this->assertSame(1.0, $strict['factor']);
        $this->assertSame(1, $strict['summary']['cues_split']);
    }

    public function testLatinTargetUsesTheConservativeDefaultFactor(): void
    {
        $file = $this->writeSrt('de.srt', [
            [0.0, 4.0, 'The quick brown fox jumps over the lazy dog near the riverbank today'],
        ]);

        $result = (new SourcePreparer())->prepare($file, 'de');
        $this->assertSame(1.0, $result['factor'], 'no measured expansion data for Latin pairs -> 1.0');
        $this->assertSame(84, $result['capacity'], '42 cpl x 2 lines');
        $this->assertSame([], $result['splits'], '51 chars project under the 84-char budget');
    }

    public function testInvalidFactorOverrideIsRejected(): void
    {
        $preparer = new SourcePreparer();
        $this->expectException(\InvalidArgumentException::class);
        $preparer->setFactorOverride(0.0);
    }

    public function testMissingFileIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new SourcePreparer())->prepare($this->tmp . '/nope.srt', 'ja');
    }

    public function testLenientParseableFilePassesThrough(): void
    {
        // Same convention as the repair mode: format errors are the
        // validator's job, not the fixer's - a file the loader accepts
        // is prepared normally (its short cues need no split).
        $file = $this->tmp . '/broken.srt';
        file_put_contents($file, "1\n00:00:01,000 --> 00:00:03,000\nHallo Welt\n\nBROKEN_LINE_WITHOUT_TIMESTAMP\nMehr Text\n\n");

        $result = (new SourcePreparer())->prepare($file, 'de');
        $this->assertTrue($result['applied']);
        $this->assertSame([], $result['splits']);
    }

    private function loadBlocks(string $path): array
    {
        return SubtitleLoader::loadFile($path)->getInternalFormat();
    }

    /**
     * @param list<array{0: float, 1: float, 2: string}> $captions
     */
    private function writeSrt(string $name, array $captions): string
    {
        $path = $this->tmp . '/' . $name;
        $blocks = [];
        foreach ($captions as $i => [$start, $end, $text]) {
            $tc = fn (float $s): string => sprintf(
                '%02d:%02d:%02d,%03d',
                0,
                intdiv((int) $s, 60),
                (int) $s % 60,
                (int) round(($s - (int) $s) * 1000)
            );
            $blocks[] = ($i + 1) . "\n" . sprintf('%s --> %s', $tc($start), $tc($end)) . "\n" . $text . "\n";
        }
        file_put_contents($path, implode("\n", $blocks));

        return $path;
    }
}
