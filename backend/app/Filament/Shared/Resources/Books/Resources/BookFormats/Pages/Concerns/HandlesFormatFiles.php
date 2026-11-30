<?php

namespace App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\Concerns;

use App\Models\BookFormat;
use App\Services\ReaderCrypto;
use Filament\Notifications\Notification;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * The ebook / sample uploads arrive as Livewire temporary files (FileUpload::storeFiles(false)).
 * After the format row is saved they are passed to ReaderCrypto (which writes only the encrypted
 * envelope to the private disk) and the temporary plain file is deleted — also when encryption fails.
 */
trait HandlesFormatFiles
{
    /** @var array<'ebook'|'sample', TemporaryUploadedFile> */
    protected array $pendingFiles = [];

    /** Remove the upload fields from the row data and keep the temporary files for after saving. */
    protected function pullFormatFiles(array $data): array
    {
        foreach (['ebook_upload' => 'ebook', 'sample_upload' => 'sample'] as $field => $key) {
            $file = $data[$field] ?? null;
            $file = is_array($file) ? Arr::first($file) : $file;
            if ($file instanceof TemporaryUploadedFile && ($data['type'] ?? $this->record?->type) === 'ebook') {
                $this->pendingFiles[$key] = $file;
            }
            unset($data[$field]);
        }

        return $data;
    }

    protected function encryptFormatFiles(BookFormat $format): void
    {
        if ($this->pendingFiles === []) {
            return;
        }
        $crypto = app(ReaderCrypto::class);

        try {
            if ($file = $this->pendingFiles['ebook'] ?? null) {
                $crypto->encryptUpload($format, $file);
            }
            if ($file = $this->pendingFiles['sample'] ?? null) {
                $crypto->encryptSampleUpload($format, $file);
            }
            Notification::make()
                ->success()
                ->title('فایل رمزنگاری و ذخیره شد')
                ->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()
                ->danger()
                ->title('رمزنگاری فایل انجام نشد')
                ->body($e->getMessage())
                ->persistent()
                ->send();
        } finally {
            foreach ($this->pendingFiles as $file) {
                rescue(fn () => $file->delete(), report: false);
            }
            $this->pendingFiles = [];
        }
    }
}
