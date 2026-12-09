<?php

namespace App\Http\Controllers\Tallora;

use App\Actions\Tallora\ExportBackup;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tallora\Day;
use App\Tallora\Today;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The two files the web hands out: the JSON backup the app can restore, and
 * the CSV for a spreadsheet. Named the way the app names them.
 */
class ExportController extends Controller
{
    public function backup(Request $request, ExportBackup $export): Response
    {
        $user = $this->user($request);
        $json = json_encode($export->handle($user), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return response()->streamDownload(fn () => print ($json), 'kippan-backup-'.$this->date($user).'.json', [
            'Content-Type' => 'application/json',
        ]);
    }

    public function csv(Request $request): Response
    {
        $user = $this->user($request);
        $csv = Today::ledger($user, withHidden: true)->csv();

        return response()->streamDownload(fn () => print ($csv), 'kippan-'.$this->date($user).'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    private function date(User $user): string
    {
        return Day::encode(Today::for($user));
    }
}
