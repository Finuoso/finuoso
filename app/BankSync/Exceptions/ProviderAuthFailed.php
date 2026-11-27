<?php

namespace App\BankSync\Exceptions;

/**
 * The credential is refused, expired or revoked. Retrying cannot help — the
 * connection needs its owner — so the sync job records it and stops.
 */
class ProviderAuthFailed extends ProviderException {}
