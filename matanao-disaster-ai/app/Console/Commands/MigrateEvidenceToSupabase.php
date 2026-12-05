<?php

namespace App\Console\Commands;

use App\Models\AccidentImage;
use App\Models\ReportImage;
use App\Support\EvidenceImage;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

class MigrateEvidenceToSupabase extends Command
{
    protected $signature = 'evidence:migrate-to-supabase
        {--dry-run : Count files without changing storage or database records}
        {--source= : Optional backup directory containing report-photos and accident-photos}';

    protected $description = 'Copy local evidence to private Supabase Storage and update image references';

    public function handle(): int
    {
        config(['services.supabase.evidence_storage' => 'supabase']);
        $copied = [];
        $updated = $missing = $failed = 0;

        foreach ([ReportImage::class, AccidentImage::class] as $model) {
            foreach ($model::query()->where('image_path', 'not like', EvidenceImage::PREFIX.'%')->cursor() as $image) {
                $original = $image->image_path;
                $path = EvidenceImage::storedPath($original);
                $localPath = $path !== null ? Storage::disk('public')->path($path) : null;
                if ($path !== null && ! is_file($localPath) && $this->option('source')) {
                    $source = realpath($this->option('source'));
                    $candidate = $source ? realpath($source.DIRECTORY_SEPARATOR.$path) : false;
                    if ($candidate && str_starts_with($candidate, $source.DIRECTORY_SEPARATOR)) {
                        $localPath = $candidate;
                    }
                }
                if ($localPath === null || ! is_file($localPath)) {
                    $missing++;

                    continue;
                }

                if ($this->option('dry-run')) {
                    $updated++;

                    continue;
                }

                try {
                    if (! isset($copied[$path])) {
                        $file = new UploadedFile($localPath, basename($path), null, null, true);
                        $reference = EvidenceImage::store($file, 'legacy');
                        // Verify that the private object is readable before changing any database reference.
                        Http::timeout(30)->withOptions(['verify' => config('services.supabase.ca_bundle') ?: true])
                            ->get(EvidenceImage::url($reference))->throw();
                        $copied[$path] = $reference;
                    }

                    $updated += $model::query()->whereKey($image->getKey())->where('image_path', $original)
                        ->update(['image_path' => $copied[$path]]);
                } catch (Throwable $exception) {
                    $failed++;
                    $this->error('An evidence image could not be migrated ('.class_basename($exception).').');
                }
            }
        }

        $this->info(($this->option('dry-run') ? 'Available' : 'Migrated')." image references: {$updated}; missing local files: {$missing}; failures: {$failed}.");
        $this->line('Local source files were preserved.');

        return $failed === 0 && $missing === 0 ? self::SUCCESS : self::FAILURE;
    }
}
