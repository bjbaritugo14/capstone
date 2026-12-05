<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if ($this->hasFunction()) {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.mobile_can_access_photo(object_name text)
                RETURNS boolean LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path TO '' AS $function$
                DECLARE officer bigint;
                BEGIN
                    officer := mobile_private.officer_id();
                    RETURN split_part(object_name, '/', 1) = auth.uid()::text
                        OR EXISTS (
                            SELECT 1 FROM public.report_images i
                            JOIN public.disaster_reports r ON r.report_id = i.report_id
                            WHERE r.user_id = officer
                                AND i.image_path = 'supabase://mobile-evidence/' || object_name
                        )
                        OR EXISTS (
                            SELECT 1 FROM public.accident_images i
                            JOIN public.vehicular_accidents a ON a.accident_id = i.accident_id
                            WHERE a.user_id = officer
                                AND i.image_path = 'supabase://mobile-evidence/' || object_name
                        );
                EXCEPTION WHEN insufficient_privilege THEN RETURN false;
                END $function$;
                SQL);
        }
    }

    public function down(): void
    {
        if ($this->hasFunction()) {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.mobile_can_access_photo(object_name text)
                RETURNS boolean LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path TO '' AS $function$
                BEGIN
                    PERFORM mobile_private.officer_id();
                    RETURN split_part(object_name, '/', 1) = auth.uid()::text;
                EXCEPTION WHEN insufficient_privilege THEN RETURN false;
                END $function$;
                SQL);
        }
    }

    private function hasFunction(): bool
    {
        return DB::getDriverName() === 'pgsql' && (bool) DB::selectOne(
            "SELECT 1 FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = 'public' AND p.proname = 'mobile_can_access_photo'"
        );
    }
};
