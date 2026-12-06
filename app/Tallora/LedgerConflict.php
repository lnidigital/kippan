<?php

namespace App\Tallora;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A write the ledger refuses because of what is already in it, such as
 * deleting an account that still has history. Renders as 409 on the API; a
 * web form catches it and shows the message.
 */
class LedgerConflict extends ConflictHttpException {}
