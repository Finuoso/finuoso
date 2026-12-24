<?php

namespace App\BankSync\Exceptions;

/**
 * The provider no longer holds this credential at all: removed already, or
 * never its own. A kind of ProviderAuthFailed, so a sync stops exactly as
 * before, but a removal that meets it is finished rather than failed, since
 * there is nothing left at the provider to bill (the removal rule in
 * docs/bank-sync-rules.md).
 */
class ProviderCredentialGone extends ProviderAuthFailed {}
