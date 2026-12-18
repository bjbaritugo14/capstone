<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if ($this->hasPolicy()) {
            DB::statement("ALTER POLICY mobile_evidence_delete ON storage.objects USING (
                bucket_id = 'mobile-evidence' AND (public.mobile_is_media_service() OR public.mobile_can_access_photo(name))
            )");
        }
    }

    public function down(): void
    {
        if ($this->hasPolicy()) {
            DB::statement("ALTER POLICY mobile_evidence_delete ON storage.objects USING (
                bucket_id = 'mobile-evidence' AND public.mobile_can_access_photo(name)
            )");
        }
    }

    private function hasPolicy(): bool
    {
        return DB::getDriverName() === 'pgsql' && (bool) DB::selectOne(
            "SELECT 1 FROM pg_policies WHERE schemaname = 'storage' AND tablename = 'objects' AND policyname = 'mobile_evidence_delete'"
        );
    }
};
