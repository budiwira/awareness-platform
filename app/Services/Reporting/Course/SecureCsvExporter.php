<?php

namespace App\Services\Reporting\Course;

use Illuminate\Validation\ValidationException;
use Normalizer;
use RuntimeException;

final class SecureCsvExporter
{
    public const ROW_LIMIT = 5000;

    public function __construct(
        private NeedsAttentionReportReadModel $needsAttention,
        private int $rowLimit = self::ROW_LIMIT,
    ) {}

    /**
     * @param  array{from: string|null, to: string|null, course: int|null, status: string|null, view: string, program: int|null, program_status: string|null, organization_mode: string, unit: int|null, topic: string|null, path: int|null, remediation_status: string|null, attention_remediation_state: string|null}  $filters
     * @return array{content:string, filename:string, row_count:int, normalized_filters:array<string, int|string|null>}
     */
    public function export(string $tenantId, string $reportType, array $filters): array
    {
        if ($reportType !== 'needs_attention') {
            throw ValidationException::withMessages(['report_type' => 'Jenis laporan CSV tidak didukung.']);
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
}
