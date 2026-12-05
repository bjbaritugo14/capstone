<?php

namespace App\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class EvidenceImage
{
    public const PREFIX = 'supabase://mobile-evidence/';

    public static function store(UploadedFile $photo, string $directory): string
    {
        if (config('services.supabase.evidence_storage') !== 'supabase') {
            $path = $photo->store($directory, 'public');
            if ($path === false) {
                throw new RuntimeException('Unable to save evidence photo.');
            }

            return $path;
        }

        $path = 'laravel/'.trim($directory, '/').'/'.$photo->hashName();
        $stream = fopen($photo->getRealPath(), 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to read evidence photo.');
        }

        try {
            self::request()->withBody($stream, $photo->getMimeType() ?: 'application/octet-stream')
                ->post(self::base().'/storage/v1/object/mobile-evidence/'.self::encoded($path))->throw();
        } finally {
            fclose($stream);
        }

        return self::PREFIX.$path;
    }

    public static function delete(?string $path): void
    {
        $path = self::storedPath($path);
        if ($path === null) {
            return;
        }
        if (! str_starts_with($path, self::PREFIX)) {
            Storage::disk('public')->delete($path);

            return;
        }

        self::request()->delete(self::base().'/storage/v1/object/mobile-evidence', [
            'prefixes' => [substr($path, strlen(self::PREFIX))],
        ])->throw();
        Cache::forget('mobile-evidence-url:'.hash('sha256', $path));
    }

    public static function url(string $path): string
    {
        $prefix = self::PREFIX;
        if (! str_starts_with($path, $prefix)) {
            return asset('storage/'.$path);
        }

        return Cache::remember('mobile-evidence-url:'.hash('sha256', $path), 3000, function () use ($path, $prefix) {
            $object = self::encoded(substr($path, strlen($prefix)));
            $signed = self::request()->post(self::base().'/storage/v1/object/sign/mobile-evidence/'.$object, ['expiresIn' => 3600])
                ->throw()->json('signedURL');

            if (! is_string($signed) || $signed === '') {
                throw new RuntimeException('Unable to create evidence photo URL.');
            }

            return self::base().'/storage/v1'.$signed;
        });
    }

    public static function storedPath(mixed $path): ?string
    {
        $value = trim(str_replace('\\', '/', (string) $path));
        if ($value === '') {
            return null;
        }
        if (str_starts_with($value, self::PREFIX)) {
            return $value;
        }
        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
            $base = self::base();
            foreach (['/storage/v1/object/sign/mobile-evidence/', '/storage/v1/object/public/mobile-evidence/'] as $prefix) {
                if ($base !== '' && str_starts_with($value, $base.$prefix)) {
                    $object = explode('?', explode('#', substr($value, strlen($base.$prefix)), 2)[0], 2)[0];

                    return self::PREFIX.rawurldecode($object);
                }
            }
            $value = rawurldecode((string) parse_url($value, PHP_URL_PATH));
        }
        $value = ltrim($value, '/');
        foreach (['public/storage/', 'storage/'] as $prefix) {
            if (str_starts_with($value, $prefix)) {
                $value = substr($value, strlen($prefix));
            }
        }

        return $value === '' ? null : $value;
    }

    private static function request(): PendingRequest
    {
        $base = self::base();
        $key = config('services.supabase.anon_key');
        $email = config('services.supabase.media_email');
        $password = config('services.supabase.media_password');
        if ($base === '' || ! $key || ! $email || ! $password) {
            throw new RuntimeException('Supabase evidence storage is not configured.');
        }
        $client = Http::timeout(30)->withOptions(['verify' => config('services.supabase.ca_bundle') ?: true])
            ->withHeaders(['apikey' => $key]);
        $sessionKey = 'mobile-evidence-session:'.hash('sha256', $base.'|'.$email);
        $token = Cache::remember($sessionKey, 3000, function () use ($client, $base, $email, $password) {
            $token = (clone $client)->post($base.'/auth/v1/token?grant_type=password', [
                'email' => $email,
                'password' => $password,
            ])->throw()->json('access_token');
            if (! is_string($token) || $token === '') {
                throw new RuntimeException('Unable to authenticate evidence storage.');
            }

            return $token;
        });

        return $client->withToken($token);
    }

    private static function base(): string
    {
        return rtrim((string) config('services.supabase.url'), '/');
    }

    private static function encoded(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
