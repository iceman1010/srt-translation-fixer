<?php

declare(strict_types=1);

namespace SrtFixer;

use SrtValidator\ReadabilityChecker;
use SrtValidator\ReadabilityProfile;
use SrtValidator\SubtitleLoader;

/**
 * Prepares a SOURCE subtitle file for translation (CLI: --prepare): cues
 * whose text would overflow the TARGET language's display capacity
 * (cpl x lines) are split into smaller cues BEFORE the text is sent to
 * the translator. With the 1:1 translator this is the only way to cure
 * the capacity class - once the translation exists, re-wrapping cannot
 * squeeze more text into a fixed cpl x lines budget, and the residual
 * report can only "report" those cues. Splitting the source halves the
 * characters the translator sees per cue, so each half translates into
 * a fitting cue of the target language.
 *
 * What preparation deliberately does NOT do: it does not chase reading
 * speed (cps). Halving characters AND seconds leaves cps unchanged -
 * measured on real en->ja material (see README "Preparation mode"), the
 * over-budget class dropped 20% -> 2% while cps stayed the same. Dense
 * cues remain TimeHarvester's problem after translation; truly hopeless
 * ones remain the condensation pass's problem.
 *
 * Splitting rules:
 *   - dialogue cues (every line starts with "-") split per speaker line
 *     first - each line is its own cue semantically;
 *   - a unit still over capacity splits into as many parts as the
 *     projection requires, at the candidate break points (clause
 *     punctuation, then whitespace) nearest an even distribution;
 *   - a cue with no safe break points (e.g. one giant token) is left
 *     untouched and reported as residual - condensation material;
 *   - timings of the parts exactly tile the original cue's interval,
 *     proportional to the parts' character share, with a best-effort
 *     minimum part duration when the cue is long enough to afford it.
 *
 * The result is accepted only after the gate (VerificationGate::verifyPrepared)
 * proves the split harmless; a rejected result is not applied.
 */
final class SourcePreparer
{
    /** A split part must keep at least this many plain characters. */
    public const MIN_PART_CHARS = 4;

    /** Best-effort minimum duration of a part, when the cue can afford it. */
    public const MIN_PART_DURATION = 0.5;

    /**
     * Projection factor by target-profile class. The only measured pair
     * is en->ja: per-cue target/source length ratio p75 = 0.75 (40-cue
     * live run through the 1:1 translator; whole-file 0.58-0.64, see
     * docs/scripts/prepare-experiment/). CJK-class profiles (ja 13 cpl,
     * zh 16 cpl) use that p75 - it over-projects slightly, which errs
     * toward catching near-misses. Latin profiles (42 cpl) keep 1.0:
     * no measured expansion data, and their capacity rarely binds at
     * all. --prepare-factor overrides for tuning.
     */
    private const CJK_CLASS_MAX_CPL = 16;
    private const CJK_CLASS_FACTOR = 0.75;

    private ?float $factorOverride = null;

    /**
     * Override the projection factor (CLI: --prepare-factor). Must be
     * positive; >1 is meaningful for expanding pairs (e.g. ja->en).
     */
    public function setFactorOverride(?float $factor): void
    {
        if ($factor !== null && $factor <= 0) {
            throw new \InvalidArgumentException('projection factor must be positive, got ' . $factor);
        }
        $this->factorOverride = $factor;
    }

    /**
     * Prepare a source file for translation into $language. Pure
     * computation: nothing is written; the prepared cue blocks are
     * returned in the envelope and can be written with
     * SrtTranslationFixer::toFile() (same envelope keys: file/blocks).
     *
     * @param string $sourceFile the untranslated subtitle file (srt or vtt)
     * @param string|null $language the language the file will be
     *        translated INTO; resolves the display capacity (cpl x
     *        lines) and the projection factor class
     * @return array{
     *     file: string,
     *     language: string|null,
     *     profile: array{cps: float, cpl: int, lines: int},
     *     factor: float,
     *     capacity: int,
     *     captions: int,
     *     applied: bool,
     *     verification: list<string>,
     *     splits: list<array<string, mixed>>,
     *     residual: list<array<string, mixed>>,
     *     blocks: list<array{start: float, end: float, lines: list<string>}>,
     *     summary: array{
     *         cues_before: int,
     *         cues_after: int,
     *         cues_split: int,
     *         projected_over_before: int,
     *         projected_over_after: int
     *     }
     * }
     * @throws \InvalidArgumentException when the file is missing or unparseable
     */
    public function prepare(string $sourceFile, ?string $language = null): array
    {
        if (!is_file($sourceFile) || !is_readable($sourceFile)) {
            throw new \InvalidArgumentException('subtitle file does not exist or is not readable: ' . $sourceFile);
        }

        try {
            $blocks = SubtitleLoader::loadFile($sourceFile)->getInternalFormat();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(
                'could not parse the subtitle file: ' . $sourceFile . ' (' . $e->getMessage() . ')',
                0,
                $e
            );
        }

        // Normalize the loader's mixed types once (the library yields
        // int seconds for whole-second times): every block in the
        // envelope carries float times and string lines.
        $blocks = array_map(
            fn (array $block): array => [
                'start' => (float) $block['start'],
                'end' => (float) $block['end'],
                'lines' => array_map('strval', $block['lines'] ?? []),
            ],
            $blocks
        );

        $profile = ReadabilityProfile::for($language);
        $capacity = (int) $profile['cpl'] * (int) $profile['lines'];
        $factor = $this->factorOverride ?? self::defaultFactor((int) $profile['cpl']);

        $prepared = [];
        $splits = [];
        foreach ($blocks as $index => $block) {
            $before = count($prepared);
            $parts = $this->splitCue($block, $capacity, $factor);
            foreach ($parts as $part) {
                $prepared[] = $part;
            }
            if (count($parts) > 1) {
                $splits[] = [
                    'caption' => $index + 1,
                    'start' => (float) $block['start'],
                    'parts' => count($parts),
                    'chars_before' => $this->plainChars($this->cueText($block['lines'])),
                    'max_part_chars' => max(array_map(
                        fn (array $p): int => $this->plainChars($this->cueText($p['lines'])),
                        $parts
                    )),
                ];
            }
        }

        $reasons = (new VerificationGate())->verifyPrepared($blocks, $prepared);
        $applied = $reasons === [];

        if (!$applied) {
            // Rejected: nothing is applied, the input is returned. The
            // residual is recomputed on the INPUT so the condensation
            // handoff stays truthful (same convention as fix()).
            $prepared = $blocks;
            $splits = [];
        }

        $residual = [];
        $overBefore = 0;
        foreach ($blocks as $block) {
            if ($this->projectedOver($this->cueText($block['lines']), $capacity, $factor)) {
                $overBefore++;
            }
        }
        $overAfter = 0;
        foreach ($prepared as $i => $block) {
            $text = $this->cueText($block['lines']);
            if (!$this->projectedOver($text, $capacity, $factor)) {
                continue;
            }
            $overAfter++;
            if ($applied) {
                $chars = $this->plainChars($text);
                $projected = (int) ceil($chars * $factor);
                $residual[] = [
                    'type' => 'projected_over_capacity',
                    'caption' => $i + 1,
                    'start' => (float) $block['start'],
                    'end' => (float) $block['end'],
                    'text' => $text,
                    'chars' => $chars,
                    'projected' => $projected,
                    'char_budget' => $capacity,
                    'chars_over' => $projected - $capacity,
                ];
            }
        }

        return [
            'file' => $sourceFile,
            'language' => $language,
            'profile' => $profile,
            'factor' => $factor,
            'capacity' => $capacity,
            'captions' => count($blocks),
            'applied' => $applied,
            'verification' => $reasons,
            'splits' => $splits,
            'residual' => $residual,
            'blocks' => $prepared,
            'summary' => [
                'cues_before' => count($blocks),
                'cues_after' => count($prepared),
                'cues_split' => count($splits),
                'projected_over_before' => $overBefore,
                'projected_over_after' => $applied ? $overAfter : $overBefore,
            ],
        ];
    }

    /** The CJK-class default factor; see the class docblock for the numbers. */
    public static function defaultFactor(int $cpl): float
    {
        return $cpl <= self::CJK_CLASS_MAX_CPL ? self::CJK_CLASS_FACTOR : 1.0;
    }

    /**
     * All final text parts of one cue, in order, each with its share of
     * the cue's timing.
     *
     * @param array{start: float, end: float, lines: list<string>} $block
     * @param list<array{start: float, end: float, lines: list<string>}>
     * @return list<array{start: float, end: float, lines: list<string>}>
     */
    private function splitCue(array $block, int $capacity, float $factor): array
    {
        $text = $this->cueText($block['lines']);
        if (trim($text) === '') {
            return [$block]; // empty cue: nothing to split, pass through
        }

        // Need-driven: only cues that project over the display capacity
        // are touched at all - under-capacity cues (including dialogue)
        // pass through exactly as they are.
        if (!$this->projectedOver($text, $capacity, $factor)) {
            return [$block];
        }

        // Dialogue first: one cue per speaker line (only when EVERY line
        // is marked - a lone leading dash is just punctuation).
        $lines = array_values(array_filter(
            array_map('trim', $block['lines']),
            fn (string $line): bool => $line !== ''
        ));
        $dialogue = count($lines) > 1 && $this->allDialogue($lines);
        $units = $dialogue ? $lines : [$text];

        // Split every unit that projects over capacity, then tile the
        // cue's interval across ALL resulting parts by character share.
        $parts = [];
        foreach ($units as $unit) {
            $unitParts = $this->projectedOver($unit, $capacity, $factor)
                ? ($this->splitUnit($unit, $capacity, $factor) ?? [$unit])
                : [$unit];
            foreach ($unitParts as $p) {
                $parts[] = $p;
            }
        }

        if (count($parts) <= 1) {
            return [$block]; // untouched: need-driven, nothing to do
        }

        return $this->tileTiming($parts, (float) $block['start'], (float) $block['end']);
    }

    /** True when every line carries the "- " (or "-") dialogue marker. */
    private function allDialogue(array $lines): bool
    {
        foreach ($lines as $line) {
            if (!str_starts_with($line, '-')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Split one unit of text into parts that all fit the projection.
     * k starts at the projection's lower bound (ceil(projected /
     * capacity)); when the break candidates cannot honour every
     * constraint at that k (an uneven split leaving a part over
     * capacity), k is increased step by step until a fitting split
     * exists or the minimum part size forbids going finer. Returns null
     * when no safe split exists (no break candidates, e.g. one giant
     * token) - the caller then leaves the cue untouched (residual).
     *
     * @return list<string>|null
     */
    private function splitUnit(string $text, int $capacity, float $factor): ?array
    {
        $length = mb_strlen($text);
        $chars = $this->plainChars($text);
        $projected = (int) ceil($chars * $factor);
        $maxK = (int) floor($chars / self::MIN_PART_CHARS);
        if ($maxK < 2) {
            return null;
        }

        $candidates = $this->breakCandidates($text, $length);
        if ($candidates === []) {
            return null;
        }

        $kStart = max(2, (int) ceil($projected / $capacity));
        for ($k = $kStart; $k <= $maxK; $k++) {
            $parts = $this->trySplitInto($text, $candidates, $k, $capacity, $factor);
            if ($parts !== null) {
                return $parts;
            }
        }

        return null;
    }

    /**
     * One attempt: $k parts cut at the candidates nearest an even
     * distribution, accepted only when every constraint holds
     * (strictly ordered cuts, each part big enough, each part fitting
     * the projection).
     *
     * @param list<int> $candidates
     * @return list<string>|null
     */
    private function trySplitInto(string $text, array $candidates, int $k, int $capacity, float $factor): ?array
    {
        $length = mb_strlen($text);

        // Nearest candidate to each even-distribution target.
        $cuts = [];
        for ($i = 1; $i < $k; $i++) {
            $target = (int) round($length * $i / $k);
            $cuts[] = $this->nearest($candidates, $target);
        }
        $cuts = array_values(array_unique($cuts));
        sort($cuts);
        if (count($cuts) < $k - 1) {
            return null;
        }

        $bounds = [0, ...$cuts, $length];
        $parts = [];
        for ($i = 0; $i < $k; $i++) {
            $part = trim(mb_substr($text, $bounds[$i], $bounds[$i + 1] - $bounds[$i]));
            if ($this->plainChars($part) < self::MIN_PART_CHARS) {
                return null;
            }
            if ($this->projectedOver($part, $capacity, $factor)) {
                return null; // uneven candidates left a part over capacity
            }
            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * Char offsets where a break is allowed: after a clause punctuation
     * run's following whitespace, and after any whitespace run. The
     * whitespace itself is consumed by the cut (the parts, joined with
     * a single space, reproduce the text modulo whitespace - which the
     * gate checks).
     *
     * @return list<int> strictly increasing char offsets in (0, length)
     */
    private function breakCandidates(string $text, int $length): array
    {
        if (preg_match_all('/[.,!?;:]+[ \t]+|\s+/u', $text, $m, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $candidates = [];
        foreach ($m[0] as [$match, $byteOffset]) {
            // PREG_OFFSET_CAPTURE gives BYTE offsets: convert through a
            // byte-based substr + mb_strlen, then step over the match
            // itself (the cut lands AFTER the whitespace run).
            $offset = mb_strlen(substr($text, 0, (int) $byteOffset)) + mb_strlen($match);
            $offset = min($offset, $length);
            if ($offset > 0 && $offset < $length) {
                $candidates[] = $offset;
            }
        }

        return array_values(array_unique($candidates));
    }

    private function nearest(array $candidates, int $target): int
    {
        $best = $candidates[0];
        $bestDist = abs($candidates[0] - $target);
        foreach ($candidates as $c) {
            $dist = abs($c - $target);
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $best = $c;
            }
        }
        return $best;
    }

    /**
     * Tile [start, end] across the parts, proportional to each part's
     * character share, with a best-effort minimum part duration when
     * the interval can afford one for every part. The parts exactly
     * cover the interval: first starts at start, last ends at end, no
     * gaps, no overlaps (the gate proves it for every prepare run).
     *
     * @param list<string> $parts
     * @return list<array{start: float, end: float, lines: list<string>}>
     */
    private function tileTiming(array $parts, float $start, float $end): array
    {
        $k = count($parts);
        $chars = array_map(fn (string $p): int => max(1, $this->plainChars($p)), $parts);
        $total = array_sum($chars);

        $cuts = [];
        $cum = 0;
        for ($i = 1; $i < $k; $i++) {
            $cum += $chars[$i - 1];
            $cuts[] = $start + ($end - $start) * ($cum / $total);
        }

        // Floor: only clampable when every part can actually get one.
        $duration = $end - $start;
        $floored = $duration >= $k * self::MIN_PART_DURATION;
        foreach ($cuts as $j => &$cut) {
            if (!$floored) {
                continue;
            }
            $i = $j + 1; // cut i separates part i-1 | part i
            $cut = min(max($cut, $start + $i * self::MIN_PART_DURATION), $end - ($k - $i) * self::MIN_PART_DURATION);
        }
        unset($cut);

        $blocks = [];
        $prev = $start;
        foreach ($parts as $i => $text) {
            $next = $i === $k - 1 ? $end : $cuts[$i];
            $blocks[] = ['start' => $prev, 'end' => $next, 'lines' => [$text]];
            $prev = $next;
        }

        return $blocks;
    }

    private function projectedOver(string $text, int $capacity, float $factor): bool
    {
        return (int) ceil($this->plainChars($text) * $factor) > $capacity;
    }

    /** Cue text as one line: the lines joined with a single space. */
    private function cueText(array $lines): string
    {
        return trim(implode(' ', array_map('strval', $lines)));
    }

    private function plainChars(string $text): int
    {
        return ReadabilityChecker::plainLength($text);
    }
}
