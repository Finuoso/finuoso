<?php

namespace App\BankSync\Exceptions;

use RuntimeException;

/**
 * Finuoso itself declining a connection change — a provider not offered, a
 * ledger another live feed already owns — as distinct from a provider saying
 * no. The message is written for the connection's owner.
 */
class ConnectionRefused extends RuntimeException {}
