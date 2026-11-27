<?php

namespace App\BankSync\Exceptions;

/**
 * The provider accepted the credential but will not answer until its owner
 * pays — a lapsed or never-started Bridge subscription. A kind of
 * ProviderAuthFailed so any handler that does not know the difference still
 * stops, but the credential is good: nothing needs claiming again, and the
 * connection recovers by itself the sync after the bill is paid. See the
 * billing rule in docs/bank-sync-rules.md.
 */
class ProviderPaymentRequired extends ProviderAuthFailed {}
