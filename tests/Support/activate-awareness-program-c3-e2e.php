<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
CourseTestDatabaseIdentity::assert(requireApplicationRole: true);

$programId = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
if (! $programId) {
    throw new InvalidArgumentException('A valid Awareness Program ID is required.');
}

$owner = DB::connection('pgsql_owner');
$program = $owner->table('awareness_programs')->where('id', $programId)->where('status', 'scheduled')->first();
if (! $program) {
    throw new RuntimeException('The scheduled Awareness Program was not found.');
}

$owner->statement('ALTER TABLE awareness_programs DISABLE TRIGGER awareness_programs_invariants');
try {
    $owner->table('awareness_programs')->where('id', $programId)->update([
        'start_at' => DB::raw("CURRENT_TIMESTAMP - INTERVAL '1 second'"),
        'updated_at' => now(),
    ]);
} finally {
    $owner->statement('ALTER TABLE awareness_programs ENABLE TRIGGER awareness_programs_invariants');
}

DB::setDefaultConnection('pgsql');
$status = Artisan::call('awareness-programs:reconcile');
if ($status !== 0) {
    throw new RuntimeException(Artisan::output());
}

$summary = $owner->table('awareness_program_assignment_resolutions')->where('awareness_program_id', $programId)
    ->selectRaw('outcome, count(*) as aggregate')->groupBy('outcome')->pluck('aggregate', 'outcome');
fwrite(STDOUT, json_encode([
    'program_id' => $programId,
    'status' => $owner->table('awareness_programs')->where('id', $programId)->value('status'),
    'created' => (int) ($summary['created'] ?? 0),
    'reused' => (int) ($summary['reused'] ?? 0),
    'blocked' => (int) ($summary['blocked'] ?? 0),
], JSON_THROW_ON_ERROR).PHP_EOL);
