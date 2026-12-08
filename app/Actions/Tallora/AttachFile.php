<?php

namespace App\Actions\Tallora;

use App\Models\Transaction;
use App\Models\TransactionAttachment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Attaches a photo or document to an entry: a receipt, an invoice, a warranty.
 * Stored on the attachments disk (local in development, S3 in production).
 */
class AttachFile
{
    /** In kilobytes, for the validator. */
    public const MAX_KB = 10240;

    public const MAX_PER_ENTRY = 20;

    /** What can be attached: photos (including iPhone HEIC) and PDFs. */
    public const MIMES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'pdf'];

    /**
     * @return array<int, string>
     */
    public static function rules(): array
    {
        return ['required', 'file', 'max:'.self::MAX_KB, 'mimes:'.implode(',', self::MIMES)];
    }

    public function handle(User $user, Transaction $entry, UploadedFile $file): TransactionAttachment
    {
        Validator::make(['file' => $file], ['file' => self::rules()], [
            'file.max' => __('A file can be up to 10 MB.'),
            'file.mimes' => __('Attach a photo (JPG, PNG, HEIC) or a PDF.'),
        ])->validate();

        if ($entry->attachments()->count() >= self::MAX_PER_ENTRY) {
            throw ValidationException::withMessages(['file' => __('An entry can have up to :max files.', ['max' => self::MAX_PER_ENTRY])]);
        }

        $disk = (string) config('filesystems.attachments');
        $extension = strtolower($file->getClientOriginalExtension() ?: ($file->guessExtension() ?? 'bin'));
        $path = $file->storeAs('attachments/'.$entry->organization_id, Str::uuid().'.'.$extension, $disk);

        if ($path === false) {
            throw ValidationException::withMessages(['file' => __('The file could not be saved. Try again.')]);
        }

        $name = Str::limit(trim($file->getClientOriginalName()) ?: 'file.'.$extension, 200, '');

        return $entry->attachments()->create([
            'organization_id' => $entry->organization_id,
            'user_id' => $user->id,
            'disk' => $disk,
            'path' => $path,
            'name' => $name,
            'mime' => $file->getMimeType() ?? 'application/octet-stream',
            'size' => (int) $file->getSize(),
        ]);
    }

    /** The file's bytes, streamed back with its own type and name. */
    public static function respond(TransactionAttachment $attachment, bool $download = false): StreamedResponse
    {
        $disposition = $download ? 'attachment' : 'inline';

        return Storage::disk($attachment->disk)->response($attachment->path, $attachment->name, [
            'Content-Type' => $attachment->mime,
            'Cache-Control' => 'private, max-age=3600',
        ], $disposition);
    }

    /**
     * The attachment, if the user is in its organization; anyone else gets a
     * 404, so an id says nothing about whether it exists.
     */
    public static function find(User $user, int $id): TransactionAttachment
    {
        $attachment = TransactionAttachment::query()->findOrFail($id);
        $organization = $attachment->organization;

        abort_unless($organization !== null && $user->belongsToOrganization($organization), 404);

        return $attachment;
    }
}
