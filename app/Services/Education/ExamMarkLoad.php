<?php

namespace App\Services\Education;

use App\Models\Exam;
use App\Models\ExamMark;

/** Loads one student's saved marks in the shape ResultCalculator expects. */
final class ExamMarkLoad
{
    public static function forStudent(Exam $e, int $studentId): array
    {
        $m = [];
        foreach (ExamMark::query()->where(['exam_id' => $e->id, 'student_id' => $studentId])->get() as $r) {
            $m[$r->component_id] = ['attendance' => $r->attendance, 'marks' => $r->marks !== null ? (string) $r->marks : null];
        }

        return $m;
    }
}
