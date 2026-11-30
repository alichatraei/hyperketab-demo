<?php

namespace App\Services;

use App\Models\BookFormat;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Encrypts uploaded ebooks for the secure reader (public/reader in the app).
 * Format = the app's books/<id>.enc.json: AES-256-GCM, 12-byte IV, ciphertext||16-byte tag (base64),
 * AAD = book id. The 32-byte content key is stored encrypted with APP_KEY and only handed out
 * inside a licence to an owner (LicenceService). The plain PDF/EPUB is never written to disk.
 */
class ReaderCrypto
{
    public function encryptUpload(BookFormat $format, UploadedFile $file): void
    {
        $this->encryptBytes($format, (string) file_get_contents($file->getRealPath()), strtolower($file->getClientOriginalExtension() ?: 'pdf'));
    }

    /** Optional free-sample PDF (first pages), encrypted with its own key. */
    public function encryptSampleUpload(BookFormat $format, UploadedFile $file): void
    {
        $this->encryptSampleBytes($format, (string) file_get_contents($file->getRealPath()));
    }

    public function encryptSampleBytes(BookFormat $format, string $plain): void
    {
        [$path, $key] = $this->writeEnvelope($format, $plain, 'books/'.$format->book_id.'.sample.enc.json');
        $format->forceFill(['sample_path' => $path, 'sample_key' => Crypt::encryptString(base64_encode($key))])->save();
    }

    /** base64 key of the sample file. */
    public function sampleKey(BookFormat $format): string
    {
        if (! $format->sample_key) {
            throw new RuntimeException('این کتاب نمونه رایگان ندارد.');
        }

        return Crypt::decryptString($format->sample_key);
    }

    /** @return array{0:string,1:string} [path, raw key] */
    private function writeEnvelope(BookFormat $format, string $plain, string $path): array
    {
        if ($plain === '') {
            throw new RuntimeException('فایل کتاب خالی است.');
        }
        $key = random_bytes(32);
        $iv = random_bytes(12);
        $tag = '';
        $aad = (string) $format->book_id;
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($cipher === false) {
            throw new RuntimeException('رمزنگاری فایل ممکن نشد.');
        }
        Storage::disk(config('hyperketab.reader.disk'))->put($path, json_encode([
            'v' => 1, 'alg' => 'AES-256-GCM', 'iv' => base64_encode($iv), 'aad' => $aad,
            'size' => strlen($plain), 'data' => base64_encode($cipher.$tag),
        ]));

        return [$path, $key];
    }

    public function encryptBytes(BookFormat $format, string $plain, string $kind = 'pdf'): void
    {
        [$path, $key] = $this->writeEnvelope($format, $plain, 'books/'.$format->book_id.'.enc.json');
        $format->forceFill([
            'file_path' => $path,
            'file_key' => Crypt::encryptString(base64_encode($key)),
            'file_iv' => null,
            'file_size' => strlen($plain),
            'file_kind' => $kind === 'epub' ? 'epub' : 'pdf',
        ])->save();
    }

    /** base64 content key — only for LicenceService. */
    public function key(BookFormat $format): string
    {
        if (! $format->file_key) {
            throw new RuntimeException('فایل این کتاب هنوز بارگذاری نشده است.');
        }

        return Crypt::decryptString($format->file_key);
    }

    /** Decrypt back (tests / admin preview only). */
    public function decrypt(BookFormat $format): string
    {
        $env = json_decode(Storage::disk(config('hyperketab.reader.disk'))->get($format->file_path), true);
        $raw = base64_decode($env['data']);
        $tag = substr($raw, -16);
        $cipher = substr($raw, 0, -16);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', base64_decode($this->key($format)), OPENSSL_RAW_DATA, base64_decode($env['iv']), $tag, $env['aad']);
        if ($plain === false) {
            throw new RuntimeException('رمزگشایی ممکن نشد.');
        }

        return $plain;
    }
}
