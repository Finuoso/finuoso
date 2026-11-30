<?php

namespace App\BankSync\Exceptions;

use RuntimeException;

/**
 * An inline sync ran past the budget a web request gave it, and stopped
 * before asking the provider for another chunk. Thrown from the fetch, so
 * nothing was mirrored or written: the caller hands the connection to the
 * queue (SyncBankConnection), which fetches it again in full.
 *
 * Deliberately not a ProviderException. The provider did nothing wrong, and
 * nothing here may land on the connection as its last error.
 */
final class SyncOutlastedRequest extends RuntimeException {}
