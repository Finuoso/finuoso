<?php

namespace App\BankSync;

/** How a user obtains what a provider's claim() takes. */
enum ConnectKind: string
{
    /** The user brings a string from the provider's own site and pastes it (SimpleFIN). */
    case Paste = 'paste';
    /** The provider's script runs in our page and hands back the claim input (a vendor's link widget, such as Plaid Link). */
    case Widget = 'widget';
}
