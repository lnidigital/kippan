<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Tallora\RestoreBackup;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A backup file as the app's BackupService exports it. All five stores must be
 * present: restoring some and not others would leave rows pointing at records
 * that no longer exist.
 */
class RestoreBackupRequest extends FormRequest
{
    /**
     * The newest store schema version this API understands.
     */
    public const SCHEMA_VERSION = RestoreBackup::SCHEMA_VERSION;

    /**
     * Rules live with the restore, so the API and the web check a file alike.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return RestoreBackup::rules($this->all());
    }
}
