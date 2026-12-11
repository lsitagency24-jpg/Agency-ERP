<?php

namespace App\Services\Education;

/**
 * The single place where an exam result is calculated (never the browser). Pure: no database, no clock.
 *
 * Marks and percentages are handled as integer hundredths, so there is no floating point drift.
 * Rules (also written in docs/PHASE_10F_01_EXAMS_RESULTS_COMPLETION_REPORT.md):
 *  - Exam attendance absent or excused  -> outcome "absent" (never a zero mark, never a fail).
 *  - Attendance not marked              -> "incomplete".
 *  - Per component: marks entered counts; component absent on a required component counts as no marks and fails the student;
 *    on an optional component it is left out. Component excused: required -> "incomplete", optional -> left out.
 *    Marks missing: required -> "incomplete" (never silently 0), optional -> left out.
 *  - Total = sum of included components; maximum = sum of the maximums of the included components.
 *  - Percentage is rounded half-up to 2 places for display only. Pass/fail and the grade use the exact value, so 39.996% never becomes 40%.
 *  - Pass needs: percentage >= pass percent, every included component with a pass mark reached, and a grade that is not a fail grade.
 */
final class ResultCalculator
{
    /** @return int hundredths */
    public static function h(string|int|float|null $v): int
    {
        return (int) round(((float) ($v ?? 0)) * 100);
    }

    public static function s(int $h): string
    {
        return number_format($h / 100, 2, '.', '');
    }

    /**
     * @param array{pass_percent:string|float,components:list<array{id:int,name:string,max:string|float,pass:string|float|null,required:bool}>,ranges:list<array{min:string|float,max:string|float,grade:string,point:string|float|null,is_pass:bool}>} $cfg
     * @param array<int,array{attendance:?string,marks:?string}> $marks keyed by component id
     */
    public static function calculate(array $cfg, ?string $attendance, array $marks): array
    {
        $out = ['outcome' => 'incomplete', 'attendance' => $attendance, 'obtained' => null, 'maximum' => null, 'percent' => null, 'grade' => null, 'grade_point' => null, 'missing' => [], 'components' => []];
        if ($attendance === 'absent' || $attendance === 'excused') {
            $out['outcome'] = 'absent';

            return $out;
        }
        if ($attendance !== 'present') {
            $out['missing'][] = 'attendance';

            return $out;
        }
        $obtained = 0;
        $maximum = 0;
        $fail = false;
        foreach ($cfg['components'] as $c) {
            $m = $marks[$c['id']] ?? ['attendance' => null, 'marks' => null];
            $max = self::h($c['max']);
            $row = ['id' => $c['id'], 'name' => $c['name'], 'max' => self::s($max), 'marks' => $m['marks'] !== null ? self::s(self::h($m['marks'])) : null, 'attendance' => $m['attendance'], 'counted' => false];
            $ca = $m['attendance'];
            if ($ca === 'absent') {
                if ($c['required']) {
                    $maximum += $max;
                    $fail = true;
                    $row['counted'] = true;
                    $row['marks'] = null;
                }
            } elseif ($ca === 'excused') {
                if ($c['required']) {
                    $out['missing'][] = $c['name'];
                }
            } elseif ($m['marks'] === null || $m['marks'] === '') {
                if ($c['required']) {
                    $out['missing'][] = $c['name'];
                }
            } else {
                $got = self::h($m['marks']);
                $obtained += $got;
                $maximum += $max;
                $row['counted'] = true;
                if ($c['pass'] !== null && $c['pass'] !== '' && $got < self::h($c['pass'])) {
                    $fail = true;
                }
            }
            $out['components'][] = $row;
        }
        if ($out['missing'] || $maximum <= 0) {
            if (! $out['missing']) {
                $out['missing'][] = 'marks';
            }

            return $out;
        }
        $out['obtained'] = self::s($obtained);
        $out['maximum'] = self::s($maximum);
        $out['percent'] = self::s(intdiv($obtained * 10000 + intdiv($maximum, 2), $maximum)); // half-up
        if ($obtained * 10000 < self::h($cfg['pass_percent']) * $maximum) {
            $fail = true;
        }
        foreach ($cfg['ranges'] as $r) {
            $lo = self::h($r['min']) * $maximum;
            $hi = self::h($r['max']) * $maximum;
            $top = self::h($r['max']) >= 10000;
            if ($obtained * 10000 >= $lo && ($top ? $obtained * 10000 <= $hi : $obtained * 10000 < $hi)) {
                $out['grade'] = $r['grade'];
                $out['grade_point'] = $r['point'] !== null ? number_format((float) $r['point'], 2, '.', '') : null;
                if (! $r['is_pass']) {
                    $fail = true;
                }
                break;
            }
        }
        $out['outcome'] = $fail ? 'fail' : 'pass';

        return $out;
    }

    /** Checks grading ranges: each within 0-100, no overlap, no gap from 0 to 100. Returns an error text or null. */
    public static function rangeError(array $ranges): ?string
    {
        if (! $ranges) {
            return 'Add at least one grade range.';
        }
        $r = array_map(fn ($x) => [self::h($x['min_percent'] ?? $x['min'] ?? 0), self::h($x['max_percent'] ?? $x['max'] ?? 0)], $ranges);
        usort($r, fn ($a, $b) => $a[0] <=> $b[0]);
        $next = 0;
        foreach ($r as [$lo, $hi]) {
            if ($lo < 0 || $hi > 10000 || $lo >= $hi) {
                return 'Each range must go from a lower to a higher percentage, between 0 and 100.';
            }
            if ($lo < $next) {
                return 'Grade ranges overlap.';
            }
            if ($lo > $next) {
                return 'There is a gap in the grade ranges (from '.self::s($next).'% to '.self::s($lo).'%).';
            }
            $next = $hi;
        }

        return $next === 10000 ? null : 'The ranges must end at 100%.';
    }
}
