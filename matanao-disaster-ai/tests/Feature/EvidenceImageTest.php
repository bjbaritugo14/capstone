<?php

namespace Tests\Feature;

use App\Support\EvidenceImage;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EvidenceImageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.supabase' => [
            'url' => 'https://evidence.test',
            'anon_key' => 'test-key',
            'media_email' => 'media@example.test',
            'media_password' => 'test-password',
            'evidence_storage' => 'supabase',
        ]]);
        Http::preventStrayRequests();
    }

    public function test_upload_is_persisted_remotely_and_displayed_using_a_signed_url(): void
    {
        Storage::fake('public');
        $file = UploadedFile::fake()->createWithContent('photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
        Http::fake([
            '*/auth/v1/token*' => Http::response(['access_token' => 'test-token']),
            '*/storage/v1/object/sign/*' => Http::response(['signedURL' => '/object/sign/mobile-evidence/photo.png?token=signed']),
            '*/storage/v1/object/mobile-evidence/*' => function (Request $request) use ($file) {
                $this->assertSame(file_get_contents($file->getRealPath()), $request->body());

                return Http::response(['Key' => 'saved']);
            },
        ]);
        $path = EvidenceImage::store($file, 'report-photos');
        $this->assertStringStartsWith(EvidenceImage::PREFIX.'laravel/report-photos/', $path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame('https://evidence.test/storage/v1/object/sign/mobile-evidence/photo.png?token=signed', EvidenceImage::url($path));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains($request->url(), '/object/mobile-evidence/laravel/report-photos/')
            && $request->hasHeader('Authorization', 'Bearer test-token'));
    }

    public function test_remote_upload_failure_is_not_replaced_with_temporary_local_storage(): void
    {
        Storage::fake('public');
        Http::fake([
            '*/auth/v1/token*' => Http::response(['access_token' => 'test-token']),
            '*/storage/v1/object/*' => Http::response(['message' => 'Denied'], 403),
        ]);
        try {
            EvidenceImage::store(UploadedFile::fake()->createWithContent('photo.png', 'image'), 'report-photos');
            $this->fail('Expected a failed storage request.');
        } catch (RequestException $exception) {
            $this->assertSame(403, $exception->response->status());
            $this->assertSame([], Storage::disk('public')->allFiles());
        }
    }

    public function test_signed_urls_are_normalized_without_saving_the_expiring_token(): void
    {
        $reference = EvidenceImage::PREFIX.'laravel/report-photos/a b.jpg';
        $this->assertSame($reference, EvidenceImage::storedPath('https://evidence.test/storage/v1/object/sign/mobile-evidence/laravel/report-photos/a%20b.jpg?token=old#mobile-object=ignored'));
        $this->assertSame($reference, EvidenceImage::storedPath($reference));
        $this->assertSame('report-photos/local.jpg', EvidenceImage::storedPath('https://app.test/storage/report-photos/local.jpg'));
    }

    public function test_delete_uses_the_remote_bucket_and_leaves_local_files_untouched(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('keep.jpg', 'keep');
        Http::fake([
            '*/auth/v1/token*' => Http::response(['access_token' => 'test-token']),
            '*/storage/v1/object/mobile-evidence' => Http::response([]),
        ]);
        EvidenceImage::delete(EvidenceImage::PREFIX.'laravel/report-photos/remove.jpg');
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request['prefixes'] === ['laravel/report-photos/remove.jpg']);
        Storage::disk('public')->assertExists('keep.jpg');
    }
}
