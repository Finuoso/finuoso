<?php

namespace App\BankSync\Providers\Plaid;

use App\BankSync\Exceptions\ProviderUnavailable;

/**
 * Plaid's PRODUCT_NOT_READY: a new connection's first pull has not finished.
 * Transient like any other ProviderUnavailable, so the engine retries it; its
 * own class only so the adapter's wait after an exchange can tell it apart.
 */
class NotReady extends ProviderUnavailable {}
