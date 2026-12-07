<?php

namespace App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\Concerns;

use App\Filament\Shared\Resources\Books\Resources\BookFormats\Schemas\BookFormatForm;
use App\Models\BookFormat;
use App\Services\AudioService;
use App\Services\ReaderCrypto;
use App\Services\ReaderPages;
use Filament\Notifications\Notification;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * The ebook / sample uploads arrive as Livewire temporary files (FileUpload::storeFiles(false)).
 * After the format row is saved they are passed to ReaderCrypto (which writes only the encrypted
 * envelope to the private disk) and the temporary plain file is deleted — also when encryption fails.
 * The audio edition's free sample is copied as is to audio/{book_id}/sample.<ext> on the private disk
 * (book_formats.sample_path; sample_key stays null — it is streamed through signed URLs, not encrypted).
 * A new ebook PDF or sample is then split into the web reader's pages (ReaderPages) — here for files up to
 * ReaderPages::SYNC_MAX_BYTES, otherwise by hk:prepare-pages from cron within minutes.
 */
trait HandlesFormatFiles
{
    /** @var array<'ebook'|'sample'|'audio_sample', TemporaryUploadedFile> */
    protected array $pendingFiles = [];

    /** Remove the upload fields from the row data and keep the temporary files for after saving. */
    protected function pullFormatFiles(array $data): array
    {
        $type = $data['type'] ?? $this->record?->type;
        foreach (['ebook_upload' => ['ebook', 'ebook'], 'sample_upload' => ['sample', 'ebook'], 'audio_sample_upload' => ['audio_sample', 'audio']] as $field => [$key, $for]) {
            $file = $data[$field] ?? null;
            $file = is_array($file) ? Arr::first($file) : $file;
            if ($file instanceof TemporaryUploadedFile && $type === $for) {
                $this->pendingFiles[$key] = $file;
            }
            unset($data[$field]);
        }

        return $data;
    }

    /** Copies the audio sample to the private disk and removes the previous one when its name changed. */
    protected function storeAudioSample(BookFormat $format, TemporaryUploadedFile $file): void
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $path = 'audio/'.$format->book_id.'/sample.'.$ext;
        $disk = AudioService::disk();
        $stream = $file->readStream();
        try {
            if (! $disk->writeStream($path, $stream)) {
                throw new \RuntimeException('ذخیره فایل روی دیسک خصوصی انجام نشد.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $old = $format->sample_path;
        $format->forceFill(['sample_path' => $path, 'sample_key' => null])->save();
        if ($old && $old !== $path) {
            $disk->delete($old);
        }
    }

    /** The web reader's pages, right away when the file is small enough for this request. */
    protected function buildWebPages(BookFormat $format): void
    {
        $format->refresh();
        if ($format->file_kind !== 'pdf' || ! $format->file_path) {
            return;
        }
        if ((int) $format->file_size > ReaderPages::SYNC_MAX_BYTES) {
            Notification::make()->info()->title('نسخه وب تا چند دقیقه دیگر ساخته می‌شود')->send();

            return;
        }
        try {
            app(ReaderPages::class)->prepare($format);
            Notification::make()
                ->success()
                ->title('نسخه وب آماده شد')
                ->body(BookFormatForm::webStatus($format->refresh()))
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->warning()
                ->title('نسخه وب ساخته نشد')
                ->body($e->getMessage().' — اپ اندروید فایل را بدون مشکل باز می‌کند.')
                ->persistent()
                ->send();
        }
    }

    protected function encryptFormatFiles(BookFormat $format): void
    {
        if ($this->pendingFiles === []) {
            return;
        }
        $crypto = app(ReaderCrypto::class);
        $audio = $format->type === 'audio';

        try {
            if ($file = $this->pendingFiles['ebook'] ?? null) {
                $crypto->encryptUpload($format, $file);
            }
            if ($file = $this->pendingFiles['sample'] ?? null) {
                $crypto->encryptSampleUpload($format, $file);
            }
            if ($file = $this->pendingFiles['audio_sample'] ?? null) {
                $this->storeAudioSample($format, $file);
            }
            Notification::make()
                ->success()
                ->title($audio ? 'نمونه صوتی ذخیره شد' : 'فایل رمزنگاری و ذخیره شد')
                ->send();
            if (! $audio && (isset($this->pendingFiles['ebook']) || isset($this->pendingFiles['sample']))) {
                $this->buildWebPages($format);
            }
        } catch (Throwable $e) {
            report($e);
            Notification::make()
                ->danger()
                ->title($audio ? 'ذخیره نمونه صوتی انجام نشد' : 'رمزنگاری فایل انجام نشد')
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
