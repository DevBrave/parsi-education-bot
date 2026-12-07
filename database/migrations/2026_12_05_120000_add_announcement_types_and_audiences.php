<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcement_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('default_audience', 20)->default('students');
            $table->boolean('requires_link')->default(false);
        });

        $generalId = DB::table('announcement_types')->insertGetId(['code' => 'general', 'name' => 'General']);
        DB::table('announcement_types')->insert([
            ['code' => 'birthday', 'name' => 'Birthday', 'default_audience' => 'selected', 'requires_link' => false],
            ['code' => 'promotion', 'name' => 'Promotion / Ad', 'default_audience' => 'students', 'requires_link' => true],
            ['code' => 'personal', 'name' => 'Personal', 'default_audience' => 'selected', 'requires_link' => false],
        ]);

        Schema::table('announcements', function (Blueprint $table) {
            $table->foreignId('announcement_type_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('audience_mode', 20)->default('students');
            $table->json('program_ids')->nullable();
            $table->boolean('without_submissions')->default(false);
            $table->string('button_text', 64)->nullable();
            $table->string('button_url', 2048)->nullable();
            $table->uuid('review_token')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        DB::table('announcements')->whereNull('announcement_type_id')->update(['announcement_type_id' => $generalId]);
        DB::table('announcements')
            ->whereJsonLength('languages', 0)
            ->where('without_program', false)
            ->where('minimum_submissions', 0)
            ->whereNull('joined_before')
            ->update(['audience_mode' => 'all_students']);
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropConstrainedForeignId('announcement_type_id');
            $table->dropColumn(['audience_mode', 'program_ids', 'without_submissions', 'button_text', 'button_url', 'review_token']);
        });

        Schema::dropIfExists('announcement_types');
    }
};
