<?php

namespace App\Actions\Tallora;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A profile photo: cropped to the middle square, shrunk to 256 px and saved
 * as a JPEG, so a full-size camera photo is never kept or sent around.
 */
class UpdateAvatar
{
    public const SIZE = 256;

    public const MAX_KB = 10240;

    public function handle(User $user, UploadedFile $file): void
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            throw ValidationException::withMessages(['photo' => __('That file is not a photo Kippan can read. Use a JPEG, PNG or WebP.')]);
        }

        $image = self::upright($image, $bytes);
        $width = imagesx($image);
        $height = imagesy($image);
        $side = min($width, $height);

        $square = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagefill($square, 0, 0, (int) imagecolorallocate($square, 255, 255, 255)); // transparent PNGs on white
        imagecopyresampled($square, $image, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), self::SIZE, self::SIZE, $side, $side);

        ob_start();
        imagejpeg($square, null, 85);
        $jpeg = (string) ob_get_clean();

        $disk = (string) config('filesystems.attachments');
        $path = 'avatars/'.$user->id.'/'.Str::uuid().'.jpg';
        Storage::disk($disk)->put($path, $jpeg);

        $old = $user->avatar_path;
        $user->forceFill(['avatar_path' => $path])->save();

        if ($old !== null) {
            Storage::disk($disk)->delete($old);
        }
    }

    public function remove(User $user): void
    {
        if ($user->avatar_path !== null) {
            Storage::disk((string) config('filesystems.attachments'))->delete($user->avatar_path);
            $user->forceFill(['avatar_path' => null])->save();
        }
    }

    /** Phone photos are often stored sideways with a note to turn them; this turns them. */
    private static function upright(\GdImage $image, string $bytes): \GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($bytes, "\xFF\xD8")) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }
}
