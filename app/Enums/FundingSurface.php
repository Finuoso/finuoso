<?php

namespace App\Enums;

/**
 * Which axis a funding notice is speaking about.
 *
 * FundingGap crosses two facts — is the year budgeted, does anything name the
 * category that pays — into four states, and those four states are true of the
 * retirement contribution axis exactly as they are of a debt payment. What is
 * *not* shared is a single word of the copy: the thing linked is a debt on one
 * and an account on the other, the fix lands on a different page, and one of
 * the four ("nothing is linked") is a mild note on the debt side and carries a
 * real caveat on this one — a pre-tax payroll deduction is invisible to the
 * budget by construction, so an unlinked retirement account may be perfectly
 * correct.
 *
 * So the copy still lives on the case, as FundingGap's docblock requires; this
 * enum only says which of the two complete sets to read. Composing one sentence
 * from a shared fragment plus a flag is the arrangement that let two call sites
 * drift before, and it is not what this is.
 */
enum FundingSurface: string
{
    case Debt = 'debt';

    case Contribution = 'contribution';
}
