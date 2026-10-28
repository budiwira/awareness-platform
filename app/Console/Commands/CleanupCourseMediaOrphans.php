<?php

namespace App\Console\Commands;

use App\Services\CourseMediaOrphanCleanupService;
use Illuminate\Console\Command;

class CleanupCourseMediaOrphans extends Command
{
    protected $signature = 'course-media:cleanup-orphans
        {--dry-run : Preview candidates without deleting anything}
        {--delete : Delete eligible storage objects and rows after a locked recheck}
        {--grace-hours= : Override the configured grace period in hours}';

    protected $description = 'Report or delete old unreferenced Course media from draft versions';

    public function handle(CourseMediaOrphanCleanupService $cleanup): int
    {
        if ($this->option('dry-run') && $this->option('delete')) {
            $this->error('Pilih --dry-run atau --delete, bukan keduanya.');

            return static::INVALID;
        }

        $graceHours = $this->option('grace-hours') === null
            ? null
            : filter_var($this->option('grace-hours'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($this->option('grace-hours') !== null && $graceHours === false) {
            $this->error('Grace period harus berupa jumlah jam positif.');

            return static::INVALID;
        }

        $report = $cleanup->cleanup((bool) $this->option('delete'), $graceHours === null ? null : (int) $graceHours);
        $mode = $report['dry_run'] ? 'DRY RUN' : 'DELETE';
        $this->info("Mode: {$mode}; grace: {$report['grace_hours']} jam.");
        $this->line("Kandidat: {$report['candidate_count']} aset / {$report['candidate_bytes']} byte.");
        $this->line("Dihapus: {$report['deleted_count']} aset / {$report['deleted_bytes']} byte.");
        $this->line("Gagal: {$report['failed_count']} aset.");
        foreach ($report['failed'] as $failure) {
            $this->warn("Aset #{$failure['id']}: {$failure['reason']}; row dipertahankan.");
        }

        return $report['failed_count'] === 0 ? static::SUCCESS : static::FAILURE;
    }
}
