<?php

namespace App\Enums;

/**
 * A kind of care, as a health plan prices it. The medical rows follow the
 * "common medical event" rows of the Summary of Benefits and Coverage — the
 * federally standardized form every insurer hands out at open enrollment — so
 * a user can copy a plan in row by row from the document in front of them.
 *
 * Dental and vision are the exception: a medical plan does not cover them, so
 * they have no row in a plan's benefits table. They are here because they are
 * still health spending an HSA, an FSA or a limited-purpose FSA can pay pre-tax,
 * and leaving them out would make a limited-purpose FSA look like pure
 * forfeiture. They never count toward a deductible or an out-of-pocket maximum.
 */
enum HealthService: string
{
    case Preventive = 'preventive';
    case PrimaryCare = 'primary_care';
    case Specialist = 'specialist';
    case UrgentCare = 'urgent_care';
    case EmergencyRoom = 'emergency_room';
    case DiagnosticTest = 'diagnostic_test';
    case Imaging = 'imaging';
    case OutpatientSurgery = 'outpatient_surgery';
    case InpatientStay = 'inpatient_stay';
    case MentalOutpatient = 'mental_outpatient';
    case MentalInpatient = 'mental_inpatient';
    case Childbirth = 'childbirth';
    case RehabTherapy = 'rehab_therapy';
    case RxTier1Retail = 'rx_tier1_retail';
    case RxTier2Retail = 'rx_tier2_retail';
    case RxTier3Retail = 'rx_tier3_retail';
    case RxTier4Retail = 'rx_tier4_retail';
    case RxTier1Mail = 'rx_tier1_mail';
    case RxTier2Mail = 'rx_tier2_mail';
    case RxTier3Mail = 'rx_tier3_mail';
    case RxTier4Mail = 'rx_tier4_mail';
    case Dental = 'dental';
    case Vision = 'vision';

    public function label(): string
    {
        return match ($this) {
            self::Preventive => 'Preventive care / screening',
            self::PrimaryCare => 'Primary care visit',
            self::Specialist => 'Specialist visit',
            self::UrgentCare => 'Urgent care',
            self::EmergencyRoom => 'Emergency room',
            self::DiagnosticTest => 'Diagnostic test (lab, x-ray)',
            self::Imaging => 'Imaging (CT, MRI, PET)',
            self::OutpatientSurgery => 'Outpatient surgery',
            self::InpatientStay => 'Hospital stay',
            self::MentalOutpatient => 'Mental health, outpatient (therapy)',
            self::MentalInpatient => 'Mental health, inpatient',
            self::Childbirth => 'Childbirth / delivery',
            self::RehabTherapy => 'Rehabilitation (PT, OT, speech)',
            self::RxTier1Retail => 'Tier 1 (generic), retail',
            self::RxTier2Retail => 'Tier 2 (preferred brand), retail',
            self::RxTier3Retail => 'Tier 3 (non-preferred brand), retail',
            self::RxTier4Retail => 'Tier 4 (specialty), retail',
            self::RxTier1Mail => 'Tier 1 (generic), mail order',
            self::RxTier2Mail => 'Tier 2 (preferred brand), mail order',
            self::RxTier3Mail => 'Tier 3 (non-preferred brand), mail order',
            self::RxTier4Mail => 'Tier 4 (specialty), mail order',
            self::Dental => 'Dental',
            self::Vision => 'Vision',
        };
    }

    /**
     * What one count of this service is called, singular — "13 visits",
     * "12 fills". The break-even chart counts one need along its axis and
     * names the unit in its sentence.
     */
    public function unit(): string
    {
        return match ($this) {
            self::DiagnosticTest => 'test',
            self::Imaging => 'scan',
            self::OutpatientSurgery => 'procedure',
            self::InpatientStay, self::MentalInpatient => 'stay',
            self::MentalOutpatient, self::RehabTherapy => 'session',
            self::Childbirth => 'delivery',
            self::RxTier1Retail, self::RxTier2Retail, self::RxTier3Retail, self::RxTier4Retail,
            self::RxTier1Mail, self::RxTier2Mail, self::RxTier3Mail, self::RxTier4Mail => 'fill',
            default => 'visit',
        };
    }

    /** The heading this service sits under in a picker or the benefits table. */
    public function group(): string
    {
        return match (true) {
            ! $this->coveredByMedicalPlan() => 'Outside the medical plan',
            str_starts_with($this->value, 'rx_') => 'Prescriptions',
            default => 'Medical care',
        };
    }

    /** False for dental and vision: no medical plan prices them. */
    public function coveredByMedicalPlan(): bool
    {
        return ! in_array($this, [self::Dental, self::Vision], true);
    }

    /**
     * What a plan does with this service until the user says otherwise. The
     * one fact stated here is the ACA's: in-network preventive care carries no
     * cost-sharing. Everything else waits for the deductible and then takes
     * the plan's own coinsurance — a structure, never a dollar figure.
     */
    public function defaultRule(): CostShareRule
    {
        return match ($this) {
            self::Preventive => CostShareRule::NoCharge,
            self::Dental, self::Vision => CostShareRule::NotCovered,
            default => CostShareRule::DeductibleThenCoinsurance,
        };
    }

    /** @return list<self> the services a plan's benefits table carries a row for */
    public static function medical(): array
    {
        return array_values(array_filter(self::cases(), fn (self $s) => $s->coveredByMedicalPlan()));
    }

    /** @return array<string, list<self>> every service, grouped for a picker */
    public static function grouped(): array
    {
        $groups = [];
        foreach (self::cases() as $service) {
            $groups[$service->group()][] = $service;
        }

        return $groups;
    }
}
