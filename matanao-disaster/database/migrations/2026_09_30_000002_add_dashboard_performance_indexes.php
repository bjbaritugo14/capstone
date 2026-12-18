<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'barangays' => ['barangays_status_name_idx', ['status', 'barangay_name']],
        'disaster_reports' => ['disaster_reports_user_dt_idx', ['user_id', 'incident_datetime']],
        'users' => ['users_email_status_idx', ['email', 'status']],
        'vehicular_accidents' => ['vehicular_accidents_user_dt_idx', ['user_id', 'incident_datetime']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => [$name, $columns]) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => [$name]) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
        }
    }
};
