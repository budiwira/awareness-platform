<?php

namespace App\Services\Reporting\Course;

use App\Services\Reporting\LearningEvidenceReconciliation;
use Illuminate\Validation\ValidationException;
use Normalizer;
use RuntimeException;

final class SecureCsvExporter
{
    public const ROW_LIMIT = 5000;

    public function __construct(
        private NeedsAttentionReportReadModel $needsAttention,
        private int $rowLimit = self::ROW_LIMIT,
        private ?LearningEvidenceReconciliation $learningEvidence = null,
    ) {}

    /**
     * @param  array{from: string|null, to: string|null, course: int|null, status: string|null, view: string, program: int|null, program_status: string|null, organization_mode: string, unit: int|null, topic: string|null, path: int|null, remediation_status: string|null, attention_remediation_state: string|null}  $filters
     * @return array{content:string, filename:string, row_count:int, normalized_filters:array<string, int|string|null>}
     */
    public function export(string $tenantId, string $reportType, array $filters): array
    {
        if (! in_array($reportType, ['needs_attention', 'course_learning', 'legacy_history'], true)) {
            throw ValidationException::withMessages(['report_type' => 'Jenis laporan CSV tidak didukung.']);
        }

        if ($reportType === 'course_learning') {
            return $this->courseLearningExport($tenantId);
        }

        if ($reportType === 'legacy_history') {
            return $this->legacyHistoryExport($tenantId);
        }

        $rows = $this->needsAttention->exportRows(
            $tenantId,
            $filters['course'],
            $filters['unit'],
            $filters['attention_remediation_state'],
            $this->rowLimit + 1,
        );
        if (count($rows) > $this->rowLimit) {
            throw ValidationException::withMessages([
                'export' => 'Ekspor melebihi batas aman baris. Persempit filter Course, unit, atau status remediasi.',
            ]);
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('CSV export stream could not be opened.');
        }

        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, [
            'Learner', 'Email', 'Course', 'Versi', 'Quiz', 'Perlu perhatian sejak UTC',
            'Percobaan digunakan', 'Batas percobaan', 'Tambahan percobaan', 'Remediasi',
            'Unit saat ini', 'Tindakan',
        ]);
        foreach ($rows as $row) {
            fputcsv($stream, array_map($this->neutralizeCell(...), [
                $row['learner'],
                $row['email'],
                $row['course'],
                (string) $row['version_number'],
                $row['quiz'],
                $row['needs_attention_at'],
                (string) $row['attempts']['used'],
                (string) $row['attempts']['limit'],
                $row['extra_attempt']['label'],
                $row['remediation']['label'],
                $row['current_unit'] ?? '',
                $row['detail_url'],
            ]));
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        if ($content === false) {
            throw new RuntimeException('CSV export stream could not be read.');
        }

        return [
            'content' => $content,
            'filename' => 'course-needs-attention-'.now('UTC')->format('Y-m-d').'.csv',
            'row_count' => count($rows),
            'normalized_filters' => [
                'course' => $filters['course'],
                'unit' => $filters['unit'],
                'remediation_state' => $filters['attention_remediation_state'],
            ],
        ];
    }

    public function neutralizeCell(mixed $value): string
    {
        $normalized = str_replace("\0", '', (string) $value);
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($normalized, Normalizer::FORM_KC) ?: $normalized;
        }

        return preg_match('/^\s*[=+\-@]/u', $normalized) === 1 ? "'".$normalized : $normalized;
    }

    /** @return array{content:string, filename:string, row_count:int, normalized_filters:array<string, int|string|null>} */
    private function courseLearningExport(string $tenantId): array
    {
        $rows = $this->learningEvidence()->courseExportRows($tenantId);

        return $this->writeCsv(
            ['Sumber', 'Learner', 'Email', 'Course', 'Versi', 'Status', 'Pretest', 'Best Posttest', 'Learning Gain', 'Percobaan digunakan', 'Percobaan tersisa', 'Attempts exhausted', 'Selesai pada'],
            array_map(fn (array $row): array => [
                'Course', $row['learner'], $row['email'], $row['course'], $row['course_version'], $row['status'],
                $row['baseline_pretest_score'], $row['best_posttest_score'], $row['learning_gain'],
                $row['posttest_attempts_used'], $row['posttest_attempts_remaining'], $row['attempts_exhausted'] ? 'Ya' : 'Tidak',
                $row['completed_at'],
            ], $rows),
            'course-learning-',
            ['source' => 'canonical_course'],
        );
    }

    /** @return array{content:string, filename:string, row_count:int, normalized_filters:array<string, int|string|null>} */
    private function legacyHistoryExport(string $tenantId): array
    {
        $rows = $this->learningEvidence()->legacyExportRows($tenantId);

        return $this->writeCsv(
            ['Sumber', 'Learner', 'Email', 'Modul legacy', 'Status', 'Skor historis', 'Pretest historis', 'Learning Gain', 'Ditugaskan pada', 'Selesai pada', 'Dibatalkan pada'],
            array_map(fn (array $row): array => [
                'Legacy Training', $row['learner'], $row['email'], $row['module'], $row['status'],
                $row['historical_score'], $row['historical_pretest_score'], '', $row['assigned_at'],
                $row['completed_at'], $row['cancelled_at'],
            ], $rows),
            'legacy-training-history-',
            ['source' => 'legacy_training'],
        );
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     * @param  array<string, int|string|null>  $filters
     * @return array{content:string, filename:string, row_count:int, normalized_filters:array<string, int|string|null>}
     */
    private function writeCsv(array $headers, array $rows, string $filenamePrefix, array $filters): array
    {
        if (count($rows) > $this->rowLimit) {
            throw ValidationException::withMessages(['export' => 'Ekspor melebihi batas aman baris.']);
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('CSV export stream could not be opened.');
        }

        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $headers);
        foreach ($rows as $row) {
            fputcsv($stream, array_map($this->neutralizeCell(...), $row));
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        if ($content === false) {
            throw new RuntimeException('CSV export stream could not be read.');
        }

        return [
            'content' => $content,
            'filename' => $filenamePrefix.now('UTC')->format('Y-m-d').'.csv',
            'row_count' => count($rows),
            'normalized_filters' => $filters,
        ];
    }

    private function learningEvidence(): LearningEvidenceReconciliation
    {
        return $this->learningEvidence ??= app(LearningEvidenceReconciliation::class);
    }
}
