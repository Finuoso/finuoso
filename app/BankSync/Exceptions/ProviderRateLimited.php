<?php

namespace App\BankSync\Exceptions;

/**
 * The provider says we are asking too often. Not retried within the job: the
 * next scheduled sync is the retry, and an eager one would only spend more of
 * the same budget.
 */
class ProviderRateLimited extends ProviderException {}
