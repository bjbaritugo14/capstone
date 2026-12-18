<?php

namespace Tests\Feature;

use App\Support\EvidenceImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EvidenceImageTest extends TestCase
{
    public function test_private_evidence_requires_a_valid_signature(): void
    {
        Storage::fake('local');
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $path = EvidenceImage::store(UploadedFile::fake()->createWithContent('photo.png', $image));
        $url = EvidenceImage::url($path);

        Storage::disk('local')->assertExists($path);
        $this->assertSame($path, EvidenceImage::storedPath($url));
        $this->assertSame($image, $this->get($url)->assertOk()->streamedContent());
        $this->get(strtok($url, '?'))->assertForbidden();
        $this->travel(25)->hours();
        $this->get($url)->assertForbidden();
    }

    public function test_legacy_public_paths_are_preserved(): void
    {
        $this->assertSame('report-photos/local.jpg', EvidenceImage::storedPath('https://app.test/storage/report-photos/local.jpg'));
        $this->assertNull(EvidenceImage::storedPath('../private.txt'));
    }
}
