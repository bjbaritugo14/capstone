<?php

namespace App\Support;

use App\Models\AccidentImage;
use App\Models\ReportImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use RuntimeException;

class EvidenceImage
{
    public static function store(UploadedFile $photo): string
    {
        $path = $photo->store('evidence', 'local');
        if ($path === false) {
            throw new RuntimeException('Unable to save evidence photo.');
        }

        return $path;
    }

    public static function delete(?string $path): void
    {
        $path = self::storedPath($path);
        if ($path === null) {
            return;
        }

        $remove = function () use ($path): void {
            if (! ReportImage::where('image_path', $path)->exists() && ! AccidentImage::where('image_path', $path)->exists()) {
                Storage::disk(str_starts_with($path, 'evidence/') ? 'local' : 'public')->delete($path);
            }
        };
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($remove);
        } else {
            $remove();
        }
    }

    public static function url(string $path): string
    {
        if (preg_match('~^evidence/([a-zA-Z0-9]+\.[a-zA-Z0-9]+)$~D', $path, $matches)) {
            return URL::temporarySignedRoute('evidence.show', now()->addHours(24), ['file' => $matches[1]]);
        }

        return asset('storage/'.$path);
    }

    public static function storedPath(mixed $path): ?string
    {
        $value = trim(str_replace('\\', '/', (string) $path));
        if (preg_match('~^https?://~i', $value)) {
            $value = rawurldecode((string) parse_url($value, PHP_URL_PATH));
        }
        $value = ltrim($value, '/');
        if (preg_match('~^evidence/[a-zA-Z0-9]+\.[a-zA-Z0-9]+$~D', $value)) {
            return $value;
        }
        foreach (['public/storage/', 'storage/'] as $prefix) {
            if (str_starts_with($value, $prefix)) {
                $value = substr($value, strlen($prefix));
                break;
            }
        }

        return $value === '' || str_contains($value, '://') || preg_match('~(^|/)[.]{1,2}(/|$)~', $value) ? null : $value;
    }
}
