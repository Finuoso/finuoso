<?php

namespace App\BankSync\Exceptions;

use RuntimeException;

/**
 * Base of the three ways a provider call fails. Messages are written for the
 * person who owns the connection and must never carry the credential.
 */
abstract class ProviderException extends RuntimeException {}
