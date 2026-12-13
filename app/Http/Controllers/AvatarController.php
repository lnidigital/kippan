<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A person's profile photo, for themselves and the people they share an
 * organization with. Everyone else gets a 404. A signed link (for push
 * notifications, which fetch the picture without signing in) needs no
 * session.
 */
class AvatarController extends Controller
{
    public function show(Request $request, User $user): StreamedResponse
    {
        $viewer = $request->user();
        abort_unless($viewer instanceof User && $viewer->canSee($user), 404);

        return $this->respond($user);
    }

    public function signed(User $user): StreamedResponse
    {
        return $this->respond($user);
    }

    private function respond(User $user): StreamedResponse
    {
        abort_if($user->avatar_path === null, 404);

        return Storage::disk((string) config('filesystems.attachments'))->response($user->avatar_path, 'avatar.jpg', [
            'Content-Type' => 'image/jpeg',
            // The address changes with each new photo, so this can be cached for long.
            'Cache-Control' => 'private, max-age=604800',
        ], 'inline');
    }
}
