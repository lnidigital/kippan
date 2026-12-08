<?php

namespace App\Http\Controllers\Tallora;

use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downloads a bank file exactly as it was imported. Only people in the
 * organization it was imported into can.
 */
class ImportFileController extends Controller
{
    public function __invoke(Request $request, int $batch): Response
    {
        /** @var User $user */
        $user = $request->user();
        $import = ImportBatch::findOrFail($batch);

        abort_unless($user->organizations()->whereKey($import->organization_id)->exists(), 404);

        return response()->streamDownload(
            fn () => print ($import->bytes()),
            $import->filename,
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }
}
