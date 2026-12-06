<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\ExportBackup;
use App\Actions\Tallora\RestoreBackup;
use App\Http\Requests\Api\V1\RestoreBackupRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Everything a user has stored, in the same file format the app's
 * BackupService writes and reads.
 */
class BackupController extends ApiController
{
    public function show(Request $request, ExportBackup $export): JsonResponse
    {
        return response()->json($export->handle($this->user($request)));
    }

    /**
     * Replace everything the user has stored with an uploaded backup.
     */
    public function update(RestoreBackupRequest $request, RestoreBackup $restore): JsonResponse
    {
        /** @var array<string, array{v: int, items: array<int, array<string, mixed>>}> $stores */
        $stores = $request->validated('stores');

        return response()->json([
            'restored' => $restore->handle($this->user($request), $stores),
        ]);
    }
}
