<?php

namespace App\Services\Courses;

use App\Models\Course;
use App\Models\CourseEnrollment;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * A course report's people table as .xlsx - the SAME filtered, sorted query
 * the screen shows (CourseReportQueryService::peopleQuery), so the file is
 * exactly the table.
 *
 * openspout streams rows to disk 1000 at a time; memory stays flat whatever
 * the size of the course.
 *
 * FORMULA INJECTION: openspout's Row::fromValues() turns any string starting
 * with "=" into a live FORMULA cell. A learner named `=HYPERLINK(...)` would
 * then run in HQ's spreadsheet. So every text value is written as an explicit
 * StringCell - it is always text, whatever it starts with.
 */
class CourseReportExporter
{
    private const HEADINGS = [
        'Name', 'Email', 'Store', 'Status', 'Overdue', 'Due date',
        'Progress %', 'Required done', 'Required total', 'Quiz score',
        'Started', 'Completed', 'Completed on time', 'Last activity',
        'Skip attempts', 'Seconds refused',
    ];

    public function __construct(private readonly CourseReportQueryService $reports) {}

    /**
     * Writes the file and returns its temporary path; the caller sends it and
     * deletes it.
     *
     * @param  array<string, mixed>  $filters  validated CourseReportRequest data
     */
    public function export(Course $course, array $filters): string
    {
        $path = tempnam(sys_get_temp_dir(), 'course-report-').'.xlsx';

        $writer = new Writer;
        $writer->openToFile($path);

        try {
            $writer->addRow($this->row([$course->title], new Style(fontBold: true, fontSize: 14)));
            if ($course->courseType) {
                $writer->addRow($this->row(['Type: '.$course->courseType->name]));
            }
            $writer->addRow($this->row([
                'Exported '.now('UTC')->format('Y-m-d H:i').' UTC'
                .' · '.(($filters['source'] ?? 'assigned') === 'self' ? 'Self-started' : 'Assigned')
                .($filters['store'] ?? null ? ' · store '.$filters['store'] : '')
                .($filters['status'] ?? null ? ' · '.$filters['status'] : ''),
            ]));
            $writer->addRow(new Row([]));
            $writer->addRow($this->row(self::HEADINGS, new Style(fontBold: true)));

            foreach ($this->reports->peopleQuery($course, $filters)->lazy(1000) as $enrollment) {
                $writer->addRow($this->row($this->cells($enrollment)));
            }
        } finally {
            $writer->close();
        }

        return $path;
    }

    public function fileName(Course $course, ?string $source = null): string
    {
        return sprintf('course-%d-report-%s%s.xlsx', $course->id, $source === 'self' ? 'self-started-' : '', now('UTC')->format('Y-m-d'));
    }

    /**
     * Strings become StringCells (never formulas); numbers stay numbers.
     *
     * @param  array<int, string|int|float|null>  $values
     */
    private function row(array $values, ?Style $style = null): Row
    {
        return new Row(array_map(
            fn ($value) => is_string($value) ? new StringCell($value, $style) : Cell::fromValue($value, $style),
            $values,
        ));
    }

    /**
     * @return array<int, string|int|float|null>
     */
    private function cells(CourseEnrollment $e): array
    {
        $onTime = match ($e->completedOnTime()) {
            true => 'Yes',
            false => 'No',
            null => '',
        };

        return [
            (string) $e->user_name,
            (string) $e->user_email,
            (string) ($e->store_code ?? ''),
            $e->status->label(),
            $e->isOverdue() ? 'Yes' : '',
            $e->due_date?->toDateString() ?? '',
            $e->progress_percent,
            $e->required_done,
            $e->required_total,
            $e->quiz_score ?? '',
            $e->started_at?->format('Y-m-d H:i') ?? '',
            $e->completed_at?->format('Y-m-d H:i') ?? '',
            $onTime,
            $e->last_activity_at?->format('Y-m-d H:i') ?? '',
            (int) $e->skip_attempts,
            (int) $e->ignored_seconds,
        ];
    }
}
