<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phishing_campaigns', function (Blueprint $table) {
            $table->foreignId('remediation_course_id')->nullable()->after('created_by')
                ->constrained('courses')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('phishing_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('remediation_course_id');
        });
    }
};
