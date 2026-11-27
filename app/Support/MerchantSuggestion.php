<?php

namespace App\Support;

use App\Enums\MerchantLabel;

/**
 * What App\Support\TransactionClassifier made of one descriptor.
 *
 * Carries the label even when it resolved onto nothing, because the two
 * outcomes are different problems and the preview says different things about
 * them: no label at all is a merchant we do not know, while a label with no
 * category is a merchant we *do* know sitting behind a mapping the user has not
 * made yet — which is fixable from one screen, and so worth naming.
 */
final class MerchantSuggestion
{
    public function __construct(
        public readonly ?int $categoryId,
        public readonly ?MerchantLabel $label,
        public readonly string $via,
    ) {}

    /** The user has decided this merchant before, on their own transactions. */
    public const VIA_HISTORY = 'history';

    /** The bundled merchant table recognized it, and the user had mapped the label. */
    public const VIA_MERCHANT = 'merchant';

    /**
     * The bundled table recognized it, nothing was mapped, and the label and one
     * of the user's categories were read as meaning the same thing.
     *
     * The weakest tier there is — two inferences stacked, the payee's label and
     * our own reading of English — so it is told apart from VIA_MERCHANT rather
     * than folded into it. The preview badges them differently for that reason;
     * neither is ever applied on the user's behalf.
     */
    public const VIA_MERCHANT_CONCEPT = 'merchant-concept';

    /**
     * A payment to a person through a payment app, deliberately left unguessed.
     * Never carries a category or a label: it exists so the preview can say why
     * the row is blank and point at a rule for that recipient, rather than look
     * like a merchant we failed to recognise.
     */
    public const VIA_PEER = 'peer';

    public function isResolved(): bool
    {
        return $this->categoryId !== null;
    }
}
