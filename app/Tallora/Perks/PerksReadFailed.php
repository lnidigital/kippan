<?php

namespace App\Tallora\Perks;

use RuntimeException;

/**
 * Reading a benefits page or text did not work; the message says why in
 * words the user can act on.
 */
final class PerksReadFailed extends RuntimeException {}
