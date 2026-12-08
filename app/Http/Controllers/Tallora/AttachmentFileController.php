<?php

namespace App\Http\Controllers\Tallora;

use App\Actions\Tallora\AttachFile;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** An attached photo or document, for anyone in its organization. */
class AttachmentFileController extends Controller
{
    public function __invoke(Request $request, int $attachment): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();

        return AttachFile::respond(AttachFile::find($user, $attachment), $request->boolean('download'));
    }
}
