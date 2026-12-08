<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\AttachFile;
use App\Models\Transaction;
use App\Models\TransactionAttachment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Photos and documents on an entry, for the app. */
class AttachmentController extends ApiController
{
    public function index(Request $request, string $transaction): JsonResponse
    {
        $user = $this->user($request);
        $entry = $this->entry($user, $transaction);

        return response()->json([
            'data' => $entry->attachments()->with('user:id,name')->oldest('id')->get()
                ->map(fn (TransactionAttachment $a) => self::present($a))->values(),
        ]);
    }

    public function store(Request $request, string $transaction): JsonResponse
    {
        $request->validate(['file' => AttachFile::rules()]);
        $user = $this->user($request);
        $entry = $this->entry($user, $transaction);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $attachment = (new AttachFile)->handle($user, $entry, $file);

        return response()->json(['data' => self::present($attachment->load('user:id,name'))], 201);
    }

    public function show(Request $request, int $attachment): StreamedResponse
    {
        return AttachFile::respond(AttachFile::find($this->user($request), $attachment), $request->boolean('download'));
    }

    public function destroy(Request $request, int $attachment): Response
    {
        AttachFile::find($this->user($request), $attachment)->discard();

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(TransactionAttachment $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->name,
            'mime' => $a->mime,
            'size' => $a->size,
            'isImage' => $a->isImage(),
            'by' => $a->user?->name,
            'createdAt' => $a->created_at?->toIso8601String(),
        ];
    }

    private function entry(User $user, string $clientId): Transaction
    {
        return $user->transactions()->where('client_id', $clientId)->firstOrFail();
    }
}
