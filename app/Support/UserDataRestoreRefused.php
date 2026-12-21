<?php

namespace App\Support;

use RuntimeException;

/**
 * Why a restore will not go ahead, in words the reader can act on. Thrown
 * before anything is written, or from inside the restore's transaction, so a
 * refusal always leaves the account exactly as it was.
 */
final class UserDataRestoreRefused extends RuntimeException {}
