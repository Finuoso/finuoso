<?php

namespace App\BankSync\Exceptions;

/**
 * The provider could not be reached or answered with a server error. Transient
 * by assumption, so the sync job retries it with backoff.
 */
class ProviderUnavailable extends ProviderException {}
